// @author Florent HAZARD <f.hazard@sowapps.com>
package com.sowapps.sohub;

import android.app.Service;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.os.Binder;
import android.os.IBinder;
import com.k2fsa.sherpa.onnx.OfflineModelConfig;
import com.k2fsa.sherpa.onnx.OfflineRecognizer;
import com.k2fsa.sherpa.onnx.OfflineRecognizerConfig;
import com.k2fsa.sherpa.onnx.OfflineStream;
import com.k2fsa.sherpa.onnx.OfflineTransducerModelConfig;
import java.io.BufferedInputStream;
import java.io.ByteArrayOutputStream;
import java.io.DataInputStream;
import java.io.IOException;
import java.io.InputStream;
import java.net.InetAddress;
import java.net.ServerSocket;
import java.net.Socket;
import java.nio.ByteBuffer;
import java.nio.ByteOrder;
import java.nio.charset.StandardCharsets;
import java.security.GeneralSecurityException;
import java.security.MessageDigest;
import java.security.SecureRandom;
import java.util.Arrays;
import java.util.Collections;
import java.util.HashMap;
import java.util.LinkedHashMap;
import java.util.Locale;
import java.util.Map;
import java.util.Set;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.SynchronousQueue;
import java.util.concurrent.ThreadPoolExecutor;
import java.util.concurrent.TimeUnit;
import javax.crypto.Cipher;
import javax.crypto.spec.GCMParameterSpec;
import javax.crypto.spec.SecretKeySpec;

/**
 * Speech to text on the phone itself, for the SoHub page only. It answers on the loopback address, to the exact origin of the
 * site, and every exchange is encrypted with a secret that only the application gave to the page. The sound is never written,
 * kept or sent elsewhere.
 */
public final class SpeechService extends Service {
    static final int PORT = 47821;
    private static final int RATE = 16000, LIMIT = RATE * 2 * 62;
    // Order, instant and mark of a request, then the sound.
    private static final int HEAD = 1 + 8 + 16, IV = 12, TAG = 16;
    private static final long REST = 5 * 60_000;
    private static final byte[] NONE = {};
    private Model model;
    private volatile ServerSocket door;
    private ExecutorService workers;
    private OfflineRecognizer recognizer;
    private long used;

    private static String random(int size) {
        byte[] raw = new byte[size];
        new SecureRandom().nextBytes(raw);
        return hex(raw);
    }

    private static String hex(byte[] raw) {
        StringBuilder text = new StringBuilder();
        for (byte value : raw) text.append(String.format("%02x", value));
        return text.toString();
    }

    // The page and the service share one secret. Whoever does not know it reads nothing and is not understood.
    private Cipher cipher(int mode, byte[] iv, int at, byte[] bound) throws GeneralSecurityException {
        byte[] key = MessageDigest.getInstance("SHA-256").digest(token(this).getBytes(StandardCharsets.UTF_8));
        Cipher cipher = Cipher.getInstance("AES/GCM/NoPadding");
        cipher.init(mode, new SecretKeySpec(key, "AES"), new GCMParameterSpec(TAG * 8, iv, at, IV));
        cipher.updateAAD(bound);
        return cipher;
    }

    // The marks of the last requests, far more than a minute can hold.
    private static final Set<String> MARKS = Collections.newSetFromMap(new LinkedHashMap<String, Boolean>() {
        @Override
        protected boolean removeEldestEntry(Map.Entry<String, Boolean> eldest) {
            return size() > 2000;
        }
    });

    private static boolean fresh(String mark) {
        synchronized (MARKS) {
            return MARKS.add(mark);
        }
    }

    private String state() {
        String[] state = model.state().split(" ");
        return "{\"state\":\"" + state[0] + "\",\"percent\":" + state[1] + "}";
    }

    static synchronized String token(Context context) {
        SharedPreferences memory = context.getSharedPreferences("speech", Context.MODE_PRIVATE);
        String token = memory.getString("token", null);
        if (token == null) {
            token = random(24);
            memory.edit().putString("token", token).commit();
        }
        return token;
    }

    @Override
    public IBinder onBind(Intent intent) {
        return new Binder();
    }

    @Override
    public void onCreate() {
        super.onCreate();
        workers = new ThreadPoolExecutor(1, 24, 30, TimeUnit.SECONDS, new SynchronousQueue<>());
        workers.execute(this::listen);
    }

    // The browser may bind during startup. Local speech is optional and never opens a socket on the UI thread.
    private void listen() {
        try (ServerSocket socket = new ServerSocket(PORT, 8, InetAddress.getByName("127.0.0.1"))) {
            door = socket;
            if (workers.isShutdown()) return;
            model = Model.of(this);
            int failures = 0;
            while (!socket.isClosed() && !workers.isShutdown()) {
                try {
                    Socket caller = socket.accept();
                    failures = 0;
                    try {
                        workers.execute(() -> answer(caller));
                    } catch (java.util.concurrent.RejectedExecutionException full) {
                        caller.close();
                    }
                } catch (IOException transientError) {
                    if (socket.isClosed() || ++failures > 3) throw transientError;
                    android.os.SystemClock.sleep(50L * failures);
                }
            }
        } catch (IOException | RuntimeException unavailable) {
            if (!workers.isShutdown()) android.util.Log.w("SoHubLaunch", "speech-unavailable");
        }
    }

    @Override
    public void onDestroy() {
        workers.shutdown();
        try {
            if (door != null) door.close();
        } catch (IOException ignored) {
        }
        // A passage being written ends first, without holding the screen.
        new Thread(() -> rest(true)).start();
        super.onDestroy();
    }

    private void answer(Socket caller) {
        try (Socket socket = caller) {
            // Short for the whole request, so that a slow caller never holds the place of the page.
            long until = System.currentTimeMillis() + 3_000;
            socket.setSoTimeout(2_000);
            DataInputStream in = new DataInputStream(new BufferedInputStream(socket.getInputStream()));
            String[] first = line(in, until).split(" ");
            Map<String, String> headers = new HashMap<>();
            for (String row = line(in, until); !row.isEmpty(); row = line(in, until)) {
                int colon = row.indexOf(':');
                if (colon < 1 || headers.size() > 60) return;
                headers.put(row.substring(0, colon).trim().toLowerCase(Locale.ROOT), row.substring(colon + 1).trim());
            }
            if (first.length != 3 || !BuildConfig.ORIGIN.equals(headers.get("origin"))) {
                reply(socket, 403, NONE);
                return;
            }
            if (first[0].equals("OPTIONS")) {
                reply(socket, 204, NONE);
                return;
            }
            int size = Integer.parseInt(headers.getOrDefault("content-length", "0"));
            if (!first[0].equals("POST") || size < IV + HEAD + TAG || size > IV + HEAD + TAG + LIMIT) {
                reply(socket, 400, NONE);
                return;
            }
            byte[] sealed = new byte[size];
            until += 5_000;
            for (int at = 0; at < size; ) {
                int got = in.read(sealed, at, size - at);
                if (got < 0 || System.currentTimeMillis() > until) return;
                at += got;
            }
            byte[] plain;
            try {
                plain = cipher(Cipher.DECRYPT_MODE, sealed, 0, "page".getBytes(StandardCharsets.UTF_8)).doFinal(sealed, IV, size - IV);
            } catch (GeneralSecurityException stranger) {
                reply(socket, 403, NONE);
                return;
            }
            // An old request heard by another application is never played again.
            if (Math.abs(System.currentTimeMillis() - ByteBuffer.wrap(plain, 1, 8).getLong()) > 60_000
                || !fresh(hex(Arrays.copyOfRange(plain, 9, HEAD)))) {
                reply(socket, 403, NONE);
                return;
            }
            String text;
            switch (plain[0]) {
                case 0:
                    text = state();
                    break;
                case 1:
                    model.fetch();
                    text = state();
                    break;
                case 2:
                    rest(true);
                    model.remove();
                    text = state();
                    break;
                case 3:
                    if ((plain.length - HEAD) % 2 != 0 || !model.state().startsWith("ready")) {
                        reply(socket, 409, NONE);
                        return;
                    }
                    text = "{\"text\":" + org.json.JSONObject.quote(write(plain)) + "}";
                    break;
                default:
                    reply(socket, 404, NONE);
                    return;
            }
            byte[] iv = new byte[IV], mark = new byte[5 + 16];
            new SecureRandom().nextBytes(iv);
            System.arraycopy("phone".getBytes(StandardCharsets.UTF_8), 0, mark, 0, 5);
            System.arraycopy(plain, 9, mark, 5, 16);
            byte[] answer = cipher(Cipher.ENCRYPT_MODE, iv, 0, mark).doFinal(text.getBytes(StandardCharsets.UTF_8));
            byte[] whole = Arrays.copyOf(iv, IV + answer.length);
            System.arraycopy(answer, 0, whole, IV, answer.length);
            reply(socket, 200, whole);
        } catch (IOException | RuntimeException | GeneralSecurityException error) {
            // The caller left or sent something else. The next request starts afresh.
        }
    }

    // One recording at a time. The model stays loaded while the person keeps speaking, then leaves the memory.
    private synchronized String write(byte[] sound) {
        float[] samples = new float[(sound.length - HEAD) / 2];
        ByteBuffer raw = ByteBuffer.wrap(sound, HEAD, sound.length - HEAD).order(ByteOrder.LITTLE_ENDIAN);
        double power = 0;
        for (int i = 0; i < samples.length; i++) {
            samples[i] = raw.getShort() / 32768f;
            power += samples[i] * samples[i];
        }
        // Silence has no words. The model would sometimes invent some.
        if (samples.length < RATE / 4 || Math.sqrt(power / samples.length) < .0015) return "";
        if (recognizer == null) recognizer = load();
        OfflineStream stream = recognizer.createStream();
        try {
            stream.acceptWaveform(samples, RATE);
            recognizer.decode(stream);
            return recognizer.getResult(stream).getText().trim();
        } finally {
            stream.release();
            used = System.currentTimeMillis();
            new android.os.Handler(getMainLooper()).postDelayed(() -> new Thread(() -> rest(false)).start(), REST + 1000);
        }
    }

    private OfflineRecognizer load() {
        OfflineTransducerModelConfig parts = new OfflineTransducerModelConfig();
        parts.setEncoder(model.path("encoder.int8.onnx"));
        parts.setDecoder(model.path("decoder.int8.onnx"));
        parts.setJoiner(model.path("joiner.int8.onnx"));
        OfflineModelConfig config = new OfflineModelConfig();
        config.setTransducer(parts);
        config.setTokens(model.path("tokens.txt"));
        config.setModelType("nemo_transducer");
        config.setNumThreads(4);
        OfflineRecognizerConfig whole = new OfflineRecognizerConfig();
        whole.setModelConfig(config);
        return new OfflineRecognizer(null, whole);
    }

    private synchronized void rest(boolean now) {
        if (recognizer == null || (!now && System.currentTimeMillis() - used < REST)) return;
        recognizer.release();
        recognizer = null;
    }

    private static void reply(Socket socket, int status, byte[] content) throws IOException {
        String head = "HTTP/1.1 " + status + " SoHub\r\nAccess-Control-Allow-Origin: " + BuildConfig.ORIGIN + "\r\nVary: Origin\r\n"
            + "Access-Control-Allow-Methods: POST\r\nAccess-Control-Allow-Headers: content-type\r\n"
            + "Access-Control-Allow-Private-Network: true\r\nAccess-Control-Max-Age: 600\r\nCache-Control: no-store\r\n"
            + "Content-Type: application/octet-stream\r\nContent-Length: " + content.length + "\r\nConnection: close\r\n\r\n";
        ByteArrayOutputStream out = new ByteArrayOutputStream();
        out.write(head.getBytes(StandardCharsets.US_ASCII));
        out.write(content);
        socket.getOutputStream().write(out.toByteArray());
        socket.getOutputStream().flush();
    }

    private static String line(InputStream in, long until) throws IOException {
        StringBuilder text = new StringBuilder();
        for (int value; (value = in.read()) != '\n'; ) {
            if (value < 0 || text.length() > 8000 || System.currentTimeMillis() > until) throw new IOException("Unreadable request");
            if (value != '\r') text.append((char) value);
        }
        return text.toString();
    }
}
