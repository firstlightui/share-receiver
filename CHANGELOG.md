# Changelog

## 1.0.0-beta1 - 2026-12-01

- Receive photos, files, links and text from the iOS and Android share sheets, configured in `config/share-receiver.php`.
- iOS: a share extension target added to NativePHP's Xcode project at build time, with an App Group shared with the app.
- Each share arrives as one batch, with its items in share order, written complete or not at all.
- `ShareReceived` reaches the live screen and Laravel listeners once per share: straight away while the app runs, otherwise when the first screen mounts or the app comes forward. `ShareReceiver::pending()`, `claim()`, `release()` and `delete()` manage the inbox; only `delete()` removes files.
- Android: shares are copied off the main thread by their own activity, so a share made while the app is closed can't crash it.
