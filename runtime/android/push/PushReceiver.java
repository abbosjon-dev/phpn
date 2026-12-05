package phpn.push;

import android.app.Activity;
import android.app.ActivityManager;
import android.app.Notification;
import android.app.NotificationChannel;
import android.app.NotificationManager;
import android.app.PendingIntent;
import android.content.BroadcastReceiver;
import android.content.Context;
import android.content.Intent;
import android.content.SharedPreferences;
import android.content.pm.PackageManager;
import android.content.pm.ResolveInfo;
import android.os.Build;
import android.util.Base64;
import android.util.Log;
import java.nio.charset.StandardCharsets;
import java.security.KeyPair;
import java.security.SecureRandom;
import java.util.ArrayDeque;
import java.util.ArrayList;
import java.util.List;
import java.util.UUID;
import org.json.JSONObject;

/**
 * phpn: receiving push notifications on Android through UnifiedPush (https://unifiedpush.org/developers/spec/android/),
 * without Google Play services or the Firebase SDK. A distributor app (ntfy, NextPush, Sunup, ...) keeps the
 * connection to its server; this receiver registers with it and gets the messages as broadcasts.
 *
 * The app (runtime/mod_push.c, over JNI from the app thread) calls subscribe(), token() and poll(). The endpoint the
 * distributor hands out, with this app's Web Push keys, is returned as a Web Push subscription JSON
 * ({"endpoint", "keys": {"p256dh", "auth"}}) — the server encrypts with Phpn\Push::webpush() as for a browser.
 * Messages are decrypted here (RFC 8291, WebPush.java); a message that is not encrypted is used as it is.
 * While the app is not in front a notification is shown (title/body of the JSON payload, or the text); the message
 * is also queued for the app (on_push 'message') — kept in memory, so only while the process lives.
 *
 * Declared in the manifest by the APK build (src/Driver.php) with the connector actions; android:hasCode="true".
 */
public final class PushReceiver extends BroadcastReceiver {
    private static final String TAG = "phpn";
    private static final String PREFS = "phpn_push";
    private static final String DIST = "org.unifiedpush.android.distributor.";
    private static final String CONN = "org.unifiedpush.android.connector.";
    private static final ArrayDeque<byte[]> inbox = new ArrayDeque<>();
    private static int notes;

    // ------------------------------------------------------------------ called by the app (mod_push.c)

    /** registers with the distributor (again: the spec asks for it at every start); the current token or null */
    public static synchronized byte[] subscribe(Context ctx, String vapid) {
        try {
            SharedPreferences p = prefs(ctx);
            String dist = distributor(ctx, p);
            if (dist == null) {
                queue('e', "no UnifiedPush distributor app is installed (for example ntfy: https://unifiedpush.org/users/distributors/)");
                return null;
            }
            keys(ctx, p); // make the Web Push keys before the first message can arrive
            askNotificationPermission(ctx);
            Intent i = new Intent(DIST + "REGISTER");
            i.setPackage(dist);
            i.putExtra("token", connectorToken(p));
            i.putExtra("application", ctx.getPackageName());
            i.putExtra("message", String.valueOf(ctx.getApplicationInfo().loadLabel(ctx.getPackageManager())));
            ArrayList<String> features = new ArrayList<>();
            features.add(DIST + "feature.BYTES_MESSAGE");
            i.putStringArrayListExtra("features", features);
            // AND_3: the distributor identifies the app by a PendingIntent of it
            i.putExtra("pi", PendingIntent.getBroadcast(ctx, 0, new Intent("org.unifiedpush.dummy_app"), PendingIntent.FLAG_IMMUTABLE));
            if (vapid != null && !vapid.isEmpty()) i.putExtra("vapid", vapid);
            ctx.sendBroadcast(i);
            Log.i(TAG, "push: registering with " + dist);
            return token(ctx);
        } catch (Exception e) {
            Log.w(TAG, "push: subscribe failed", e);
            queue('e', String.valueOf(e.getMessage()));
            return null;
        }
    }

    /** the subscription JSON of the current endpoint, or null */
    public static synchronized byte[] token(Context ctx) {
        try {
            SharedPreferences p = prefs(ctx);
            String endpoint = p.getString("endpoint", null);
            return endpoint == null ? null : subscription(ctx, p, endpoint).getBytes(StandardCharsets.UTF_8);
        } catch (Exception e) {
            return null;
        }
    }

    /** the next event for the app: a type byte ('t' token, 'm' message, 'e' error) and UTF-8 data; null when none */
    public static synchronized byte[] poll() {
        return inbox.poll();
    }

    // ------------------------------------------------------------------ broadcasts from the distributor

    @Override
    public void onReceive(Context ctx, Intent intent) {
        String action = intent.getAction();
        if (action == null) return;
        synchronized (PushReceiver.class) {
            SharedPreferences p = prefs(ctx);
            String token = intent.getStringExtra("token");
            if (token == null || !token.equals(p.getString("token", null))) {
                Log.w(TAG, "push: " + action + " for an unknown token, ignored");
                return;
            }
            try {
                if (action.equals(CONN + "NEW_ENDPOINT")) {
                    String endpoint = intent.getStringExtra("endpoint");
                    if (endpoint == null) return;
                    boolean changed = !endpoint.equals(p.getString("endpoint", null));
                    p.edit().putString("endpoint", endpoint).apply();
                    Log.i(TAG, "push: endpoint " + (changed ? "received" : "confirmed"));
                    queue('t', subscription(ctx, p, endpoint));
                } else if (action.equals(CONN + "REGISTRATION_FAILED")) {
                    String reason = intent.getStringExtra("reason");
                    queue('e', "UnifiedPush registration failed" + (reason != null ? ": " + reason : ""));
                } else if (action.equals(CONN + "UNREGISTERED")) {
                    p.edit().remove("endpoint").apply();
                    queue('e', "unregistered by the UnifiedPush distributor");
                } else if (action.equals(CONN + "MESSAGE")) {
                    message(ctx, p, intent);
                }
            } catch (Exception e) {
                Log.w(TAG, "push: " + action + " failed", e);
            }
        }
    }

    private static void message(Context ctx, SharedPreferences p, Intent intent) throws Exception {
        byte[] body = intent.getByteArrayExtra("bytesMessage");
        if (body == null) {
            String m = intent.getStringExtra("message"); // distributors before BYTES_MESSAGE
            if (m == null) return;
            body = m.getBytes(StandardCharsets.UTF_8);
        }
        if (WebPush.looksEncrypted(body)) {
            try {
                String[] k = keys(ctx, p);
                body = WebPush.decrypt(body, WebPush.privateKey(b64(k[0])), b64(k[1]), b64(k[2]));
            } catch (Exception e) {
                Log.w(TAG, "push: a message did not decrypt, dropped", e);
                return;
            }
        }
        String text = new String(body, StandardCharsets.UTF_8);
        queue('m', text);
        if (!inFront()) show(ctx, text);
        String id = intent.getStringExtra("id");
        if (id != null) {
            Intent ack = new Intent(DIST + "MESSAGE_ACK");
            ack.setPackage(p.getString("distributor", ""));
            ack.putExtra("token", p.getString("token", ""));
            ack.putExtra("id", id);
            ctx.sendBroadcast(ack);
        }
    }

    // ------------------------------------------------------------------ helpers

    private static void queue(char type, String data) {
        byte[] d = data.getBytes(StandardCharsets.UTF_8);
        byte[] e = new byte[d.length + 1];
        e[0] = (byte) type;
        System.arraycopy(d, 0, e, 1, d.length);
        synchronized (PushReceiver.class) {
            while (inbox.size() >= 100) inbox.poll();
            inbox.add(e);
        }
    }

    private static SharedPreferences prefs(Context ctx) {
        return ctx.getSharedPreferences(PREFS, Context.MODE_PRIVATE);
    }

    private static String connectorToken(SharedPreferences p) {
        String t = p.getString("token", null);
        if (t == null) {
            t = UUID.randomUUID().toString();
            p.edit().putString("token", t).apply();
        }
        return t;
    }

    /** the saved distributor if it is still installed, else the first one found (saved) */
    private static String distributor(Context ctx, SharedPreferences p) {
        PackageManager pm = ctx.getPackageManager();
        List<ResolveInfo> found = pm.queryBroadcastReceivers(new Intent(DIST + "REGISTER"), 0);
        String saved = p.getString("distributor", null);
        String first = null;
        for (ResolveInfo r : found) {
            String pkg = r.activityInfo.packageName;
            if (pkg.equals(ctx.getPackageName())) continue;
            if (pkg.equals(saved)) return saved;
            if (first == null) first = pkg;
        }
        if (first != null && !first.equals(saved)) p.edit().putString("distributor", first).remove("endpoint").apply();
        return first;
    }

    /** [private key PKCS#8, public point, auth secret], base64url — made once */
    private static String[] keys(Context ctx, SharedPreferences p) throws Exception {
        String priv = p.getString("priv", null), pub = p.getString("pub", null), auth = p.getString("auth", null);
        if (priv == null || pub == null || auth == null) {
            KeyPair kp = WebPush.newKeyPair();
            byte[] secret = new byte[16];
            new SecureRandom().nextBytes(secret);
            priv = b64(kp.getPrivate().getEncoded());
            pub = b64(WebPush.rawPublic(kp.getPublic()));
            auth = b64(secret);
            p.edit().putString("priv", priv).putString("pub", pub).putString("auth", auth).apply();
        }
        return new String[] {priv, pub, auth};
    }

    private static String subscription(Context ctx, SharedPreferences p, String endpoint) throws Exception {
        String[] k = keys(ctx, p);
        JSONObject keys = new JSONObject();
        keys.put("p256dh", k[1]);
        keys.put("auth", k[2]);
        JSONObject s = new JSONObject();
        s.put("endpoint", endpoint);
        s.put("keys", keys);
        return s.toString();
    }

    private static String b64(byte[] b) {
        return Base64.encodeToString(b, Base64.URL_SAFE | Base64.NO_PADDING | Base64.NO_WRAP);
    }

    private static byte[] b64(String s) {
        return Base64.decode(s, Base64.URL_SAFE | Base64.NO_PADDING | Base64.NO_WRAP);
    }

    /** is the app's activity on screen? */
    private static boolean inFront() {
        ActivityManager.RunningAppProcessInfo info = new ActivityManager.RunningAppProcessInfo();
        ActivityManager.getMyMemoryState(info);
        return info.importance <= ActivityManager.RunningAppProcessInfo.IMPORTANCE_FOREGROUND;
    }

    /** Android 13+: notifications need POST_NOTIFICATIONS (in the manifest), asked for once */
    private static void askNotificationPermission(Context ctx) {
        if (Build.VERSION.SDK_INT < 33 || !(ctx instanceof Activity)) return;
        final Activity a = (Activity) ctx;
        if (a.checkSelfPermission("android.permission.POST_NOTIFICATIONS") == PackageManager.PERMISSION_GRANTED) return;
        a.runOnUiThread(new Runnable() {
            public void run() { a.requestPermissions(new String[] {"android.permission.POST_NOTIFICATIONS"}, 7302); }
        });
    }

    /** a notification for a message (channel "phpn", as notify() uses); a tap opens the app */
    private static void show(Context ctx, String text) {
        String title = null, body = text, tag = null;
        try {
            JSONObject j = new JSONObject(text);
            JSONObject n = j.optJSONObject("notification");
            if (n == null) n = j;
            title = n.optString("title", null);
            body = n.optString("body", n.optString("message", ""));
            tag = j.optString("tag", null);
        } catch (Exception e) {
            // plain text
        }
        if (title == null || title.isEmpty()) title = String.valueOf(ctx.getApplicationInfo().loadLabel(ctx.getPackageManager()));
        NotificationManager nm = (NotificationManager) ctx.getSystemService(Context.NOTIFICATION_SERVICE);
        if (nm == null) return;
        Notification.Builder b;
        if (Build.VERSION.SDK_INT >= 26) {
            nm.createNotificationChannel(new NotificationChannel("phpn", "Notifications", NotificationManager.IMPORTANCE_DEFAULT));
            b = new Notification.Builder(ctx, "phpn");
        } else {
            b = new Notification.Builder(ctx);
        }
        int icon = ctx.getApplicationInfo().icon;
        b.setSmallIcon(icon != 0 ? icon : android.R.drawable.ic_dialog_info).setContentTitle(title).setAutoCancel(true);
        if (body != null && !body.isEmpty()) b.setContentText(body).setStyle(new Notification.BigTextStyle().bigText(body));
        Intent launch = ctx.getPackageManager().getLaunchIntentForPackage(ctx.getPackageName());
        if (launch != null) {
            b.setContentIntent(PendingIntent.getActivity(ctx, 0, launch, PendingIntent.FLAG_IMMUTABLE | PendingIntent.FLAG_UPDATE_CURRENT));
        }
        int id = tag != null && !tag.isEmpty() ? 200000 + (tag.hashCode() & 0xffff) : 300000 + (++notes % 1000);
        nm.notify(id, b.build());
    }
}
