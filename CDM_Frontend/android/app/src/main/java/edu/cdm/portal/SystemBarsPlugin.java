package edu.cdm.portal;

import android.graphics.Color;
import android.view.View;
import android.view.Window;
import androidx.core.view.WindowCompat;
import androidx.core.view.WindowInsetsControllerCompat;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;

/**
 * Lets the page colour the status and navigation bars to match the top of the current screen,
 * with dark or light icons (see src/services/androidApp.js). Nothing else is exposed.
 */
@CapacitorPlugin(name = "CDMSystemBars")
public class SystemBarsPlugin extends Plugin {

    @PluginMethod
    public void setColors(PluginCall call) {
        final int color;
        try {
            color = Color.parseColor(call.getString("color", ""));
        } catch (RuntimeException error) { // empty or unknown colour strings
            call.reject("Unsupported colour");
            return;
        }
        final boolean dark = Boolean.TRUE.equals(call.getBoolean("dark", false));
        getActivity().runOnUiThread(() -> {
            apply(getActivity().getWindow(), getBridge().getWebView(), color, dark);
            call.resolve();
        });
    }

    static void apply(Window window, View webView, int color, boolean dark) {
        window.getDecorView().setBackgroundColor(color);
        if (webView != null && webView.getParent() instanceof View) ((View) webView.getParent()).setBackgroundColor(color);
        WindowInsetsControllerCompat controller = WindowCompat.getInsetsController(window, window.getDecorView());
        controller.setAppearanceLightStatusBars(!dark);
        controller.setAppearanceLightNavigationBars(!dark);
    }
}
