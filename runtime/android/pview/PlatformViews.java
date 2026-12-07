package phpn.pview;

import android.app.Activity;
import android.content.Context;
import android.graphics.Color;
import android.graphics.drawable.ColorDrawable;
import android.media.MediaPlayer;
import android.net.Uri;
import android.os.Build;
import android.util.Log;
import android.view.Gravity;
import android.view.KeyEvent;
import android.view.MotionEvent;
import android.view.View;
import android.view.WindowManager;
import android.view.inputmethod.InputMethodManager;
import android.webkit.JavascriptInterface;
import android.webkit.ValueCallback;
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
 * the WebView / VideoView inside it at the full box (offset by what is clipped away).
 * Focus: the popups start out not focusable, so the app keeps the keyboard and the Back button. A touch on a web view
 * makes its popup focusable (a web page's text field then gets the soft keyboard and the typed keys); a touch
 * anywhere else (the app's surface: ACTION_OUTSIDE, the popups are not touch-modal) or Back makes it not focusable
 * again, which hands the keyboard back to the app (Back also hides the soft keyboard in the same step).
 * Every method runs on the main thread (called through JNI); what the views report goes back through report().
 */
public final class PlatformViews {
    /** implemented in ui_android.c: queues {type: "pview", id, event, data} for the app */
    static native void report(int id, String event, String data);

    private static final String BRIDGE = "window.phpn=window.phpn||{postMessage:function(m){phpnBridge.postMessage(String(m));}};";

    private static final String TAG = "phpn";

    private static final class Entry {
        Popup popup;
        FrameLayout frame;
        View view;
        View box; /* placed at the widget's box: the web view, or a black box with the video centered in it */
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

    /**
     * A PopupWindow that only this class closes: PopupWindow dismisses itself on Back (and on an outside touch) while
     * it is focusable; here that gives the focus back to the app instead.
     */
    static final class Popup extends PopupWindow {
        private boolean closing;

        Popup(View content) {
            super(content, 1, 1, false);
        }

        @Override
        public void dismiss() {
            if (closing) {
                super.dismiss();
            } else {
                blur(this);
            }
        }

        void close() {
            closing = true;
            try {
                super.dismiss();
            } finally {
                closing = false;
            }
        }
    }

    /** a WebView that, focused by a tap, shows the soft keyboard once its window has the focus (if an editable has it) */
    static final class Web extends WebView {
        boolean wantIme;
        Popup popup;

        Web(Activity a) {
            super(a);
        }

        /** Back while the page has the focus: the keyboard goes down and the app gets the focus back (in one step) */
        @Override
        public boolean dispatchKeyEventPreIme(KeyEvent ev) {
            if (ev.getKeyCode() == KeyEvent.KEYCODE_BACK && popup != null && popup.isFocusable()) {
                if (ev.getAction() == KeyEvent.ACTION_UP) blur(popup);
                return true;
            }
            return super.dispatchKeyEventPreIme(ev);
        }

        @Override
        public void onWindowFocusChanged(boolean hasFocus) {
            super.onWindowFocusChanged(hasFocus);
            if (!hasFocus || !wantIme) return;
            wantIme = false;
            evaluateJavascript("(function(e){return !!e&&(e.isContentEditable||/^(INPUT|TEXTAREA|SELECT)$/.test(e.tagName))})(document.activeElement)",
                    new ShowIme(this));
        }
    }

    /** the answer to Web's question "is an editable element focused?": then the soft keyboard */
    @SuppressWarnings("rawtypes") // (d8 34.0.0 fails on this class with its generic signature)
    static final class ShowIme implements ValueCallback {
        private final View view;

        ShowIme(View view) {
            this.view = view;
        }

        @Override
        public void onReceiveValue(Object v) {
            if (!"true".equals(v)) return;
            InputMethodManager imm = (InputMethodManager) view.getContext().getSystemService(Context.INPUT_METHOD_SERVICE);
            if (imm != null) imm.showSoftInput(view, 0);
        }
    }

    /** a touch on a web view: its popup takes the focus (keys and the soft keyboard go to the page) */
    private static void focus(Entry e) {
        if (e.popup.isFocusable()) return;
        e.popup.setFocusable(true);
        if (e.popup.isShowing()) e.popup.update();
        ((Web) e.view).wantIme = true;
        e.view.requestFocus();
        Log.i(TAG, "platform views: web view focused");
    }

    /** the focus back to the app: a touch outside the popup, Back */
    static void blur(PopupWindow p) {
        if (!p.isFocusable()) return;
        View root = p.getContentView();
        InputMethodManager imm = (InputMethodManager) root.getContext().getSystemService(Context.INPUT_METHOD_SERVICE);
        if (imm != null && root.getWindowToken() != null) imm.hideSoftInputFromWindow(root.getWindowToken(), 0);
        p.setFocusable(false);
        if (p.isShowing()) p.update();
        Log.i(TAG, "platform views: web view unfocused");
    }

    /** outside touches still reach the app below while a popup is focusable (setTouchModal: API 29, hidden before) */
    private static void notTouchModal(PopupWindow p) {
        if (Build.VERSION.SDK_INT >= 29) {
            p.setTouchModal(false);
            return;
        }
        try {
            PopupWindow.class.getMethod("setTouchModal", boolean.class).invoke(p, false);
        } catch (Exception ex) {
            Log.i(TAG, "platform views: setTouchModal: " + ex);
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
            FrameLayout holder = new FrameLayout(act);
            holder.setBackgroundColor(Color.BLACK);
            // a VideoView keeps the video's aspect ratio: centered in the box, black around it
            holder.addView(v, new FrameLayout.LayoutParams(FrameLayout.LayoutParams.MATCH_PARENT, FrameLayout.LayoutParams.MATCH_PARENT, Gravity.CENTER));
            e.box = holder;
        } else {
            final Web w = new Web(act);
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
            e.box = w;
        }
        e.frame.addView(e.box, new FrameLayout.LayoutParams(1, 1));
        final Popup popup = new Popup(e.frame);
        e.popup = popup;
        if (e.view instanceof Web) ((Web) e.view).popup = popup;
        popup.setTouchable(true);
        popup.setClippingEnabled(false);
        popup.setBackgroundDrawable(new ColorDrawable(Color.TRANSPARENT));
        // the app's layout follows the soft keyboard (adjustResize) and moves the popup: it must not pan by itself
        popup.setSoftInputMode(WindowManager.LayoutParams.SOFT_INPUT_ADJUST_NOTHING);
        popup.setOutsideTouchable(true);
        notTouchModal(popup);
        popup.setTouchInterceptor(new View.OnTouchListener() {
            @Override
            public boolean onTouch(View v, MotionEvent ev) {
                if (ev.getAction() == MotionEvent.ACTION_OUTSIDE) {
                    blur(popup); // a touch on the app (or another view): the app gets the focus back
                    return true;
                }
                return false;
            }
        });
        if (e.view instanceof Web) {
            final Entry fe = e;
            e.view.setOnTouchListener(new View.OnTouchListener() {
                @Override
                public boolean onTouch(View v, MotionEvent ev) {
                    if (ev.getActionMasked() == MotionEvent.ACTION_DOWN) focus(fe);
                    return false;
                }
            });
        }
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
        e.box.setLayoutParams(lp);
        boolean show = !hidden && vw > 0 && vh > 0;
        if (!show) {
            if (e.popup.isShowing()) {
                blur(e.popup);
                e.popup.close();
            }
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
            Log.i(TAG, "platform views: #" + id + " " + e.view.getClass().getSuperclass().getName() + " shown at " + vx + "," + vy + " " + vw + "x" + vh);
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
        if (e.popup.isShowing()) {
            blur(e.popup);
            e.popup.close();
        }
        if (e.view instanceof WebView) {
            ((WebView) e.view).destroy();
        } else if (e.view instanceof VideoView) {
            ((VideoView) e.view).stopPlayback();
        }
    }
}
