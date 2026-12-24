# FreeChat Android

这是一个轻量 WebView 容器，首次启动会要求输入已经部署的 FreeChat HTTPS 地址。地址保存到应用本地，之后直接打开聊天界面。网页中的图片、文件和 ZIP 选择会通过 Android 文件选择器交给 WebView。

## 构建

在 Windows 上设置 `JAVA_HOME` 指向 JDK 17，设置 `ANDROID_HOME` 指向 Android SDK，然后运行

```powershell
gradle.bat --offline assembleDebug
```

Debug APK 位于 `app/build/outputs/apk/debug/app-debug.apk`。它使用 Android debug 签名，适合测试安装。`assembleRelease` 会生成未签名 release APK，正式发布需要使用自己的签名密钥签名。
