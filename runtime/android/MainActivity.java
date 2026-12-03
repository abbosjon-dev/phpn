package {{PACKAGE}};

import android.app.Activity;
import android.graphics.Color;
import android.graphics.Typeface;
import android.os.Bundle;
import android.widget.ScrollView;
import android.widget.TextView;
import java.nio.charset.StandardCharsets;

/** phpn: PHP sintaksisida yozilgan dastur native kutubxona (libphpnapp.so) sifatida ishlaydi */
public class MainActivity extends Activity {
    static { System.loadLibrary("phpnapp"); }

    private static native byte[] runPhpn(String filesDir);

    private TextView out;

    @Override
    protected void onCreate(Bundle state) {
        super.onCreate(state);
        out = new TextView(this);
        out.setTypeface(Typeface.MONOSPACE);
        out.setTextSize(13);
        out.setTextColor(Color.rgb(30, 30, 40));
        out.setPadding(36, 48, 36, 36);
        out.setText("phpn ishga tushmoqda...");
        ScrollView scroll = new ScrollView(this);
        scroll.setBackgroundColor(Color.rgb(250, 250, 252));
        scroll.addView(out);
        setContentView(scroll);
        new Thread(new Runner(this, getFilesDir().getAbsolutePath())).start();
    }

    /** PHP dasturini fon oqimida ishga tushiradi (UI bloklanmasin) */
    static final class Runner implements Runnable {
        private final MainActivity activity;
        private final String dir;

        Runner(MainActivity activity, String dir) {
            this.activity = activity;
            this.dir = dir;
        }

        public void run() {
            String text = new String(runPhpn(dir), StandardCharsets.UTF_8);
            activity.runOnUiThread(new Show(activity.out, text));
        }
    }

    /** Natijani ekranga chiqaradi (UI oqimida) */
    static final class Show implements Runnable {
        private final TextView view;
        private final String text;

        Show(TextView view, String text) {
            this.view = view;
            this.text = text;
        }

        public void run() { view.setText(text); }
    }
}
