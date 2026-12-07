package phpn.pview;

import android.app.Activity;
import android.graphics.Color;
import android.graphics.drawable.ColorDrawable;
import android.media.MediaPlayer;
import android.net.Uri;
import android.view.Gravity;
import android.view.View;
import android.webkit.JavascriptInterface;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.FrameLayout;
import android.widget.MediaController;
import android.widget.PopupWindow;
import android.widget.VideoView;

import org.json.JSONObject;

import java.util.HashMap;

/**
 * Native platform views of a phpn UI app ({webview}, {video}: runtime/ui_pview.c, driven by runtime/ui_android.c).
 * A NativeActivity owns its window's surface, so views added to its content are never drawn: each platform view
 * lives in its own PopupWindow over the activity, sized and placed at the visible part of the widget's box, with
 * the WebView / VideoView inside it at the full box (offset by what is clipped away). The popups are not focusable,
 * so the app keeps the keyboard and the back button.
 * Every method runs on the main thread (called through JNI); what the views report goes back through report().
 */
public final class PlatformViews {
    /** implemented in ui_android.c: queues {type: "pview", id, event, data} for the app */
    static native void report(int id, String event, String data);

    private static final String BRIDGE = "window.phpn=window.phpn||{postMessage:function(m){phpnBridge.postMessage(String(m));}};";

    private static final class Entry {
        PopupWindow popup;
        FrameLayout frame;
        View view;
        String props = "";
        String url = "";
        int[] at = new int[4];
    }

    private static final HashMap<Integer, Entry> views = new HashMap<>();

    /** JavaScript -> app: phpn.postMessage(text) (also phpnBridge.postMessage) */
    public static final class Bridge {
        private final int id;

        Bridge(int id) {
            this.id = id;
        }

        @JavascriptInterface
        public void postMessage(String m) {
            report(id, "message", m == null ? "" : m);
        }
    }

    /** a VideoView that reports play and pause (from its media controller too) */
    static final class Player extends VideoView {
        private final int id;

        Player(Activity a, int id) {
            super(a);
            this.id = id;
        }

        @Override
        public void start() {
            super.start();
            report(id, "play", "");
        }

        @Override
        public void pause() {
            super.pause();
            report(id, "pause", "");
        }
    }

    private static Entry create(final Activity act, final int id, String kind) {
        Entry e = new Entry();
        e.frame = new FrameLayout(act);
        e.frame.setClipChildren(true);
        if ("video".equals(kind)) {
            e.frame.setBackgroundColor(Color.BLACK);
            final Player v = new Player(act, id);
            v.setOnErrorListener(new MediaPlayer.OnErrorListener() {
                @Override
                public boolean onError(MediaPlayer mp, int what, int extra) {
                    report(id, "error", "media error " + what + "/" + extra);
                    return true;
                }
            });
            v.setOnCompletionListener(new MediaPlayer.OnCompletionListener() {
                @Override
                public void onCompletion(MediaPlayer mp) {
                    report(id, "ended", "");
                }
            });
            e.view = v;
        } else {
            WebView w = new WebView(act);
            w.getSettings().setJavaScriptEnabled(true);
            w.getSettings().setDomStorageEnabled(true);
            w.addJavascriptInterface(new Bridge(id), "phpnBridge");
            w.setWebViewClient(new WebViewClient() {
                @Override
                public void onPageFinished(WebView view, String url) {
                    view.evaluateJavascript(BRIDGE, null);
                    report(id, "load", url == null ? "" : url);
                }

                @Override
                @SuppressWarnings("deprecation")
                public void onReceivedError(WebView view, int code, String description, String failingUrl) {
                    report(id, "error", description == null ? "error " + code : description);
                }
            });
            e.view = w;
        }
        e.frame.addView(e.view, new FrameLayout.LayoutParams(1, 1));
        e.popup = new PopupWindow(e.frame, 1, 1, false);
        e.popup.setTouchable(true);
        e.popup.setClippingEnabled(false);
        e.popup.setBackgroundDrawable(new ColorDrawable(Color.TRANSPARENT));
        return e;
    }

    private static void apply(Entry e, String props) {
        JSONObject o;
        try {
            o = new JSONObject(props);
        } catch (Exception ex) {
            o = new JSONObject();
        }
        if (e.view instanceof WebView) {
            WebView w = (WebView) e.view;
            String url = o.optString("url", "");
            if (!url.isEmpty()) {
                if (!url.equals(e.url)) {
                    e.url = url;
                    w.loadUrl(url);
                }
            } else {
                e.url = "";
                w.loadDataWithBaseURL(null, "<script>" + BRIDGE + "</script>" + o.optString("html", ""), "text/html", "utf-8", null);
            }
            return;
        }
        final Player v = (Player) e.view;
        final boolean loop = o.optBoolean("loop"), muted = o.optBoolean("muted"), autoplay = o.optBoolean("autoplay");
        if (o.optBoolean("controls")) {
            MediaController mc = new MediaController(v.getContext());
            mc.setAnchorView(v);
            v.setMediaController(mc);
        } else {
            v.setMediaController(null);
        }
        v.setOnPreparedListener(new MediaPlayer.OnPreparedListener() {
            @Override
            public void onPrepared(MediaPlayer mp) {
                mp.setLooping(loop);
                if (muted) mp.setVolume(0f, 0f);
                report(v.id, "load", e.url);
                if (autoplay) v.start();
            }
        });
        String src = o.optString("src", "");
        if (!src.equals(e.url)) {
            e.url = src;
            if (!src.isEmpty()) v.setVideoURI(Uri.parse(src));
        }
    }

    /**
     * Creates or updates view id. Box (x, y, w, h) and visible part (vx, vy, vw, vh) in window pixels; hidden:
     * covered by an overlay of the app, or scrolled away.
     */
    public static void update(final Activity act, final int id, final String kind, final String props, final int x, final int y,
                              final int w, final int h, final int vx, final int vy, final int vw, final int vh, final boolean hidden) {
        Entry e = views.get(id);
        if (e == null) {
            e = create(act, id, kind);
            views.put(id, e);
        }
        if (!props.equals(e.props)) {
            e.props = props;
            apply(e, props);
        }
        FrameLayout.LayoutParams lp = new FrameLayout.LayoutParams(Math.max(1, w), Math.max(1, h));
        lp.leftMargin = x - vx;
        lp.topMargin = y - vy;
        lp.gravity = Gravity.LEFT | Gravity.TOP;
        e.view.setLayoutParams(lp);
        boolean show = !hidden && vw > 0 && vh > 0;
        if (!show) {
            if (e.popup.isShowing()) e.popup.dismiss();
            return;
        }
        if (e.popup.isShowing()) {
            e.popup.update(vx, vy, vw, vh);
            return;
        }
        e.popup.setWidth(vw);
        e.popup.setHeight(vh);
        View anchor = act.getWindow().getDecorView();
        try {
            e.popup.showAtLocation(anchor, Gravity.LEFT | Gravity.TOP, vx, vy);
        } catch (RuntimeException ex) {
            // the activity's window is not attached yet: try again shortly
            anchor.postDelayed(new Runnable() {
                @Override
                public void run() {
                    Entry cur = views.get(id);
                    if (cur != null && !cur.popup.isShowing()) update(act, id, kind, props, x, y, w, h, vx, vy, vw, vh, hidden);
                }
            }, 200);
        }
    }

    /** the view is gone from the app's frame */
    public static void remove(int id) {
        Entry e = views.remove(id);
        if (e == null) return;
        if (e.popup.isShowing()) e.popup.dismiss();
        if (e.view instanceof WebView) {
            ((WebView) e.view).destroy();
        } else if (e.view instanceof VideoView) {
            ((VideoView) e.view).stopPlayback();
        }
    }
}
