# HijaMarket Mobile App

Native iOS / Android app (Expo + React Native, SDK 56) for the Forex CRM,
covering **three roles in one app**: Client (trader), Partner/IB, and Admin.
Talks to the PHP **`/api/v1`** JWT backend (`../api`).

## Run locally
```bash
# 1) start the API (from the repo root)
php -S 127.0.0.1:8099 -t api api/_devrouter.php

# 2) start the app
cd mobile-app
npx expo start            # press w (web), a (Android), i (iOS)
```
The app auto-points at `http://127.0.0.1:8099/v1` in dev (`10.0.2.2` on Android
emulators) and `https://admin.hijamarket.com/api/v1` in production — see
`src/config.js`.

## Structure
```
App.js                    Providers + StatusBar
src/
  config.js               API base URL per environment
  theme.js                Dark palette, money/status helpers, role accents
  storage.js              SecureStore (native) / AsyncStorage (web) tokens
  api.js                  Axios + bearer injection + auto token-refresh
  hooks.js                useFetch (load / pull-to-refresh / error)
  auth/AuthContext.js     login, 2FA, refresh-on-boot, logout
  components/ui.js        Screen, Card, Button, Field, Badge, StatTile, ...
  navigation/RootNavigator.js   role-based stacks + bottom tabs
  screens/
    LoginScreen.js        role picker + password + TOTP step
    common/MoreScreen.js  profile, change password, logout (all roles)
    client/  dashboard, accounts, transactions, deposit/withdraw, tickets, notifications
    ib/      dashboard, referred clients, earnings + withdrawal
    admin/   overview, approvals (approve→MT5), client search
```

## Auth flow
1. `POST /auth/login {role,email|username,password}`
2. If client 2FA on → `{twofa:'totp',challenge}` → `POST /auth/2fa {challenge,code}`
3. Tokens stored securely; `api.js` refreshes transparently on 401.

## Publishing to App Store / Play Store
Uses Expo Application Services (EAS):
```bash
npm i -g eas-cli
eas login
eas build:configure
eas build --platform ios       # App Store binary
eas build --platform android   # Play Store binary (.aab)
eas submit -p ios              # / -p android
```
Update `app.json` (`ios.bundleIdentifier`, `android.package`, icons/splash) and
set the production API URL before building.

## Notes
- Splash/icon are the Expo defaults — replace `assets/icon.png` & `assets/splash-icon.png`
  with branded artwork before release.
- Push notifications (`expo-notifications` + an FCM token endpoint) are the
  recommended next addition.
