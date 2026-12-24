package com.enoogo.freechat;

import android.app.Activity;
import android.content.Intent;
import android.content.SharedPreferences;
import android.graphics.Color;
import android.net.Uri;
import android.os.Bundle;
import android.view.View;
import android.webkit.CookieManager;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Button;
import android.widget.EditText;
import android.widget.LinearLayout;
import android.widget.TextView;
import android.widget.Toast;

public class MainActivity extends Activity {
    private static final int FILE_CHOOSER = 42;
    private ValueCallback<Uri[]> fileCallback;
    private WebView webView;
    private SharedPreferences preferences;
    private static final int BLUE = Color.rgb(79, 100, 245);

    @Override public void onCreate(Bundle state) {
        super.onCreate(state);
        preferences = getSharedPreferences("freechat", MODE_PRIVATE);
        String saved = preferences.getString("server_url", "");
        if (saved.isEmpty()) showSetup(); else showWeb(saved);
    }

    private void showSetup() {
        LinearLayout root = new LinearLayout(this);
        root.setOrientation(LinearLayout.VERTICAL); root.setPadding(48, 80, 48, 48); root.setBackgroundColor(Color.rgb(247,248,252));
        TextView title = new TextView(this); title.setText("FreeChat"); title.setTextSize(32); title.setTextColor(Color.rgb(25,31,45)); title.setPadding(0,0,0,12); root.addView(title);
        TextView hint = new TextView(this); hint.setText("输入已部署的 FreeChat 网址"); hint.setTextSize(16); hint.setTextColor(Color.rgb(95,103,120)); hint.setPadding(0,0,0,24); root.addView(hint);
        EditText url = new EditText(this); url.setSingleLine(true); url.setHint("https://chat.example.com/FreeChat-1.0.0/"); url.setText(preferences.getString("server_url", "")); root.addView(url, new LinearLayout.LayoutParams(-1, 58));
        Button open = new Button(this); open.setText("打开聊天"); open.setTextColor(Color.WHITE); open.setBackgroundColor(BLUE); LinearLayout.LayoutParams buttonParams = new LinearLayout.LayoutParams(-1, 58); buttonParams.topMargin = 24; root.addView(open, buttonParams);
        open.setOnClickListener(v -> { String value = url.getText().toString().trim(); if (!value.startsWith("https://")) { Toast.makeText(this, "请输入 HTTPS 网址", Toast.LENGTH_SHORT).show(); return; } preferences.edit().putString("server_url", value).apply(); showWeb(value); });
        setContentView(root);
    }

    private void showWeb(String url) {
        webView = new WebView(this); WebSettings settings = webView.getSettings(); settings.setJavaScriptEnabled(true); settings.setDomStorageEnabled(true); settings.setAllowFileAccess(true); settings.setAllowContentAccess(true); settings.setSupportZoom(false); settings.setBuiltInZoomControls(false);
        CookieManager.getInstance().setAcceptCookie(true); CookieManager.getInstance().setAcceptThirdPartyCookies(webView, true);
        webView.setWebViewClient(new WebViewClient() { @Override public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest req) { return false; } });
        webView.setWebChromeClient(new WebChromeClient() { @Override public boolean onShowFileChooser(WebView view, ValueCallback<Uri[]> callback, FileChooserParams params) { if (fileCallback != null) fileCallback.onReceiveValue(null); fileCallback = callback; Intent intent = params.createIntent(); try { startActivityForResult(intent, FILE_CHOOSER); } catch (Exception e) { fileCallback = null; return false; } return true; } });
        setContentView(webView); webView.loadUrl(url);
    }

    @Override protected void onActivityResult(int requestCode, int resultCode, Intent data) { super.onActivityResult(requestCode, resultCode, data); if (requestCode == FILE_CHOOSER && fileCallback != null) { Uri[] results = resultCode == RESULT_OK && data != null && data.getData() != null ? new Uri[]{data.getData()} : null; fileCallback.onReceiveValue(results); fileCallback = null; } }
    @Override public void onBackPressed() { if (webView != null && webView.canGoBack()) webView.goBack(); else super.onBackPressed(); }
}
