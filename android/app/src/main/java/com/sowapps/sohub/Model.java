// @author Florent HAZARD <f.hazard@sowapps.com>
package com.sowapps.sohub;

import android.app.ActivityManager;
import android.app.DownloadManager;
import android.content.Context;
import android.content.SharedPreferences;
import android.database.Cursor;
import android.net.Uri;
import android.os.Build;
import java.io.File;
import java.io.FileInputStream;
import java.io.IOException;
import java.io.InputStream;
import java.security.MessageDigest;
import java.util.Arrays;

/** The speech model kept on the phone: Parakeet TDT 0.6B v3, NVIDIA, CC-BY-4.0. Fetched once, on Wi-Fi, when the person asks. */
final class Model {
    private static final String SOURCE = "https://huggingface.co/csukuangfj/sherpa-onnx-nemo-parakeet-tdt-0.6b-v3-int8/resolve/main/";
    private static final long SIZE = 671_607_391L, ROOM = 1_000_000_000L, MEMORY = 5_500_000_000L;
    private static final String[][] FILES = {
        {"encoder.int8.onnx", "75746d7d8c3c386eb12e4a853f97bc821c577f2635aba078777ed3466c5dfd2f"},
        {"decoder.int8.onnx", "0222a86147299d4dee90edf95b6d13827edb42ad8b7c9cf0b2582f030937c0b5"},
        {"joiner.int8.onnx", "cbd02f3696e9944970111fb439d9c3fd365a80374565f13f2b9c7007d253fc98"},
        {"tokens.txt", "d58544679ea4bc6ac563d1f545eb7d474bd6cfa467f0a6e2c1dc1c7d37e3c35d"},
    };
    private final Context context;
    private final DownloadManager downloads;
    private final SharedPreferences memory;
    private boolean checking;
    private int round;

    private static Model only;

    // One for the whole process: the service can start again while files are being checked.
    static synchronized Model of(Context context) {
        if (only == null) only = new Model(context.getApplicationContext());
        return only;
    }

    private Model(Context context) {
        this.context = context;
        downloads = context.getSystemService(DownloadManager.class);
        memory = context.getSharedPreferences("speech", Context.MODE_PRIVATE);
    }

    /** One word for the page, and a percentage while something moves. */
    synchronized String state() {
        ActivityManager.MemoryInfo info = new ActivityManager.MemoryInfo();
        context.getSystemService(ActivityManager.class).getMemoryInfo(info);
        if (info.totalMem < MEMORY || !Arrays.asList(Build.SUPPORTED_ABIS).contains("arm64-v8a") || folder() == null) return "unfit 0";
        if (memory.getBoolean("ready", false)) {
            boolean whole = true;
            for (String[] item : FILES) whole = whole && file(item[0]).isFile();
            return whole ? "ready 100" : fail();
        }
        if (checking) return "checking 100";
        String ids = memory.getString("downloads", "");
        if (ids.isEmpty()) return memory.getBoolean("failed", false) ? "failed 0" : "absent 0";
        long done = 0;
        int finished = 0;
        for (String id : ids.split(",")) {
            try (Cursor row = downloads.query(new DownloadManager.Query().setFilterById(Long.parseLong(id)))) {
                if (row == null || !row.moveToFirst()) return fail();
                int status = row.getInt(row.getColumnIndexOrThrow(DownloadManager.COLUMN_STATUS));
                if (status == DownloadManager.STATUS_FAILED) return fail();
                if (status == DownloadManager.STATUS_SUCCESSFUL) finished++;
                done += Math.max(0, row.getLong(row.getColumnIndexOrThrow(DownloadManager.COLUMN_BYTES_DOWNLOADED_SO_FAR)));
            }
        }
        if (finished == FILES.length) {
            checking = true;
            int current = round;
            new Thread(() -> check(current)).start();
            return "checking 100";
        }
        return "loading " + Math.min(99, done * 100 / SIZE);
    }

    synchronized void fetch() {
        String now = state();
        if (!now.startsWith("absent") && !now.startsWith("failed")) return;
        if (folder().getUsableSpace() < SIZE + ROOM) {
            memory.edit().putBoolean("failed", true).apply();
            return;
        }
        clear();
        StringBuilder ids = new StringBuilder();
        for (String[] item : FILES) {
            long id = downloads.enqueue(new DownloadManager.Request(Uri.parse(SOURCE + item[0]))
                .setTitle(context.getString(R.string.model_title))
                .setAllowedOverMetered(false).setAllowedOverRoaming(false)
                .setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE)
                .setDestinationUri(Uri.fromFile(file(item[0]))));
            ids.append(ids.length() == 0 ? "" : ",").append(id);
        }
        memory.edit().putString("downloads", ids.toString()).remove("failed").apply();
    }

    synchronized void remove() {
        clear();
        memory.edit().remove("failed").apply();
    }

    String path(String name) {
        return file(name).getAbsolutePath();
    }

    // A file that differs from the published one is never loaded.
    private void check(int current) {
        boolean good = true;
        for (String[] item : FILES) good = good && item[1].equals(digest(file(item[0])));
        synchronized (this) {
            // Removed or asked again meanwhile: this result is about files that are gone.
            if (current != round) return;
            checking = false;
            if (good) memory.edit().putBoolean("ready", true).remove("downloads").apply();
            else fail();
        }
    }

    private String fail() {
        clear();
        memory.edit().putBoolean("failed", true).apply();
        return "failed 0";
    }

    private void clear() {
        round++;
        checking = false;
        for (String id : memory.getString("downloads", "").split(",")) if (!id.isEmpty()) downloads.remove(Long.parseLong(id));
        memory.edit().remove("downloads").remove("ready").apply();
        for (String[] item : FILES) file(item[0]).delete();
    }

    private File folder() {
        return context.getExternalFilesDir("speech");
    }

    private File file(String name) {
        return new File(folder(), name);
    }

    private static String digest(File file) {
        try (InputStream in = new FileInputStream(file)) {
            MessageDigest sum = MessageDigest.getInstance("SHA-256");
            byte[] part = new byte[1 << 20];
            for (int size; (size = in.read(part)) > 0; ) sum.update(part, 0, size);
            StringBuilder text = new StringBuilder();
            for (byte value : sum.digest()) text.append(String.format("%02x", value));
            return text.toString();
        } catch (IOException | java.security.NoSuchAlgorithmException error) {
            return "";
        }
    }
}
