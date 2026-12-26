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
import java.util.HashMap;
import java.util.Locale;
import java.util.Map;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.SynchronousQueue;
import java.util.concurrent.ThreadPoolExecutor;
import java.util.concurrent.TimeUnit;
import javax.crypto.Mac;
import javax.crypto.spec.SecretKeySpec;

/**
 * Speech to text on the phone itself, for the SoHub page only. It answers on the loopback address, to the exact origin of the
 * site and with a secret that only the application gave to the page. The sound is never written, kept or sent elsewhere.
 */
public final class SpeechService extends Service {
    static final int PORT = 47821;
    private static final int RATE = 16000, LIMIT = RATE * 2 * 62;
    private static final long REST = 5 * 60_000;
    private final String nonce = random(16);
    private Model model;
    private ServerSocket door;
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

    private String proof(String words) {
        try {
            Mac mac = Mac.getInstance("HmacSHA256");
            mac.init(new SecretKeySpec(token(this).getBytes(StandardCharsets.UTF_8), "HmacSHA256"));
            return hex(mac.doFinal(words.getBytes(StandardCharsets.UTF_8)));
        } catch (GeneralSecurityException error) {
            throw new IllegalStateException(error);
        }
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
        model = new Model(this);
        workers = new ThreadPoolExecutor(1, 24, 30, TimeUnit.SECONDS, new SynchronousQueue<>());
        try {
            door = new ServerSocket(PORT, 8, InetAddress.getByName("127.0.0.1"));
        } catch (IOException busy) {
            return; // Another application holds the address. It cannot prove itself, so the page uses the installation.
        }
        workers.execute(() -> {
            while (!door.isClosed()) {
                try {
                    Socket caller = door.accept();
                    try {
                        workers.execute(() -> answer(caller));
                    } catch (java.util.concurrent.RejectedExecutionException full) {
                        caller.close();
                    }
                } catch (IOException closed) {
                    if (door.isClosed()) return;
                }
            }
        });
    }

    @Override
    public void onDestroy() {
        try {
            if (door != null) door.close();
        } catch (IOException ignored) {
        }
        workers.shutdown();
        // A passage being written ends first, without holding the screen.
        new Thread(() -> rest(true)).start();
        super.onDestroy();
    }

    private void answer(Socket caller) {
        try (Socket socket = caller) {
            // Short until the caller is known.
            socket.setSoTimeout(2_000);
            DataInputStream in = new DataInputStream(new BufferedInputStream(socket.getInputStream()));
            String[] first = line(in).split(" ");
            Map<String, String> headers = new HashMap<>();
            for (String row = line(in); !row.isEmpty(); row = line(in)) {
                int colon = row.indexOf(':');
                if (colon < 1 || headers.size() > 60) return;
                headers.put(row.substring(0, colon).trim().toLowerCase(Locale.ROOT), row.substring(colon + 1).trim());
            }
            if (first.length != 3 || !BuildConfig.ORIGIN.equals(headers.get("origin"))) {
                reply(socket, 403, "");
                return;
            }
            if (first[0].equals("OPTIONS")) {
                reply(socket, 204, "");
                return;
            }
            // Proves to the page that this is the application, and gives it what its own proof must answer to.
            if (first[0].equals("GET") && first[1].matches("/hello\\?[0-9a-f]{32}")) {
                reply(socket, 200, "{\"proof\":\"" + proof("phone " + first[1].substring(7)) + "\",\"nonce\":\"" + nonce + "\"}");
                return;
            }
            String given = headers.getOrDefault("x-sohub-phone", "");
            if (!MessageDigest.isEqual(given.getBytes(StandardCharsets.UTF_8), proof("page " + nonce).getBytes(StandardCharsets.UTF_8))) {
                reply(socket, 403, "");
                return;
            }
            switch (first[0] + " " + first[1]) {
                case "GET /state":
                    break;
                case "POST /model":
                    model.fetch();
                    break;
                case "DELETE /model":
                    rest(true);
                    model.remove();
                    break;
                case "POST /text":
                    int size = Integer.parseInt(headers.getOrDefault("content-length", "0"));
                    if (size <= 0 || size > LIMIT || size % 2 != 0) {
                        reply(socket, 400, "");
                        return;
                    }
                    socket.setSoTimeout(10_000);
                    byte[] sound = new byte[size];
                    in.readFully(sound);
                    if (!model.state().startsWith("ready")) {
                        reply(socket, 409, "");
                        return;
                    }
                    reply(socket, 200, "{\"text\":" + quote(write(sound)) + "}");
                    return;
                default:
                    reply(socket, 404, "");
                    return;
            }
            String[] state = model.state().split(" ");
            reply(socket, 200, "{\"state\":\"" + state[0] + "\",\"percent\":" + state[1] + "}");
        } catch (IOException | RuntimeException error) {
            // The caller left or sent something else. The next request starts afresh.
        }
    }

    // One recording at a time. The model stays loaded while the person keeps speaking, then leaves the memory.
    private synchronized String write(byte[] sound) {
        float[] samples = new float[sound.length / 2];
        ByteBuffer raw = ByteBuffer.wrap(sound).order(ByteOrder.LITTLE_ENDIAN);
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

    private static void reply(Socket socket, int status, String body) throws IOException {
        byte[] content = body.getBytes(StandardCharsets.UTF_8);
        String head = "HTTP/1.1 " + status + " SoHub\r\nAccess-Control-Allow-Origin: " + BuildConfig.ORIGIN + "\r\nVary: Origin\r\n"
            + "Access-Control-Allow-Methods: GET, POST, DELETE\r\nAccess-Control-Allow-Headers: x-sohub-phone, content-type\r\n"
            + "Access-Control-Allow-Private-Network: true\r\nAccess-Control-Max-Age: 600\r\nCache-Control: no-store\r\n"
            + "Content-Type: application/json\r\nContent-Length: " + content.length + "\r\nConnection: close\r\n\r\n";
        ByteArrayOutputStream out = new ByteArrayOutputStream();
        out.write(head.getBytes(StandardCharsets.US_ASCII));
        out.write(content);
        socket.getOutputStream().write(out.toByteArray());
        socket.getOutputStream().flush();
    }

    private static String line(InputStream in) throws IOException {
        StringBuilder text = new StringBuilder();
        for (int value; (value = in.read()) != '\n'; ) {
            if (value < 0 || text.length() > 8000) throw new IOException("Unreadable request");
            if (value != '\r') text.append((char) value);
        }
        return text.toString();
    }

    private static String quote(String text) {
        return org.json.JSONObject.quote(text);
    }
}
