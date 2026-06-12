# Build the Android APK (test it on your phone)

The app is already wired to the **live** API:
`https://admin.hijamarket.com/mobile-api/v1` (used automatically in release builds).

EAS builds run on Expo's cloud and need **your** Expo account, so these steps are
run by you (one-time login). Takes ~10–15 min for the first build.

## One-time
```bash
npm install -g eas-cli          # or use: npx eas-cli@latest <cmd>
eas login                       # create a free account at expo.dev if needed
cd mobile-app
eas init                        # links this app, writes extra.eas.projectId into app.json
```

## Build the installable APK
```bash
cd mobile-app
eas build --platform android --profile preview
```
- `preview` profile = a direct-install **.apk** (see `eas.json`).
- When it finishes, the terminal prints a URL **and a QR code**.

## Install on your phone
1. On the Android phone, open the build URL (or scan the QR) → **Download**.
2. Tap the downloaded `.apk` → allow “Install from unknown sources” if prompted → Install.
3. Open **HijaMarket**, pick a role, and sign in with a real CRM account.

## Verify it works before installing
```bash
curl https://admin.hijamarket.com/mobile-api/v1/health
# {"success":true,"data":{"status":"ok",...,"db":true,"mt5":true}}
```

## Later: Play Store / App Store
```bash
eas build --platform android --profile production   # .aab for Play Store
eas build --platform ios     --profile production   # needs an Apple Developer account
eas submit  -p android        # uploads to Play Console
eas submit  -p ios            # uploads to App Store Connect
```

## Notes / before public release
- Replace the placeholder artwork: `assets/icon.png`, `assets/splash-icon.png`.
- Bundle id / package are `com.hijamarket.app` (change in `app.json` if needed).
- To point a build at a different API without code changes, edit
  `src/config.js` (`API_BASE`) and rebuild.
