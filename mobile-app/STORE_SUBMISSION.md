# Publishing HijaMarket to the stores

The app is build-ready. Submission needs **your** developer accounts (these are the
only blockers). `eas.json` already has a `submit.production` profile wired — you
just provide the credentials below, then run one command.

---

## 🤖 Google Play (Android) — what you provide

1. **Google Play Console account** ($25 one-time) → create the app
   `com.hijamarket.app`, fill the store listing (name, description, screenshots,
   privacy policy URL, content rating, data-safety form).
2. **A service-account JSON key** so EAS can upload automatically:
   - Play Console → *Setup → API access* → create/link a Google Cloud project.
   - Create a **service account**, grant it *Release* permission in Play Console.
   - Download its **JSON key**, save it here as
     **`mobile-app/play-service-account.json`** (already git-ignored).

### Build the Play bundle (.aab) + submit
```bash
cd mobile-app
eas build  --platform android --profile production    # produces the .aab
eas submit --platform android --profile production    # uploads to the "internal" track as a draft
```
- First upload to a track must sometimes be done manually in the console; after
  that `eas submit` works for every release.
- Promote internal → closed/open testing → production in the Play Console UI.

---

## 🍎 App Store (iOS) — what you provide

1. **Apple Developer Program** membership ($99/yr).
2. In `eas.json` → `submit.production.ios`, replace:
   - `appleId` — your Apple ID email
   - `appleTeamId` — from developer.apple.com → Membership
   - `ascAppId` — the app's numeric ID from App Store Connect (create the app first)

### Build + submit
```bash
cd mobile-app
eas build  --platform ios --profile production        # EAS manages signing/certs
eas submit --platform ios --profile production         # uploads to App Store Connect / TestFlight
```

---

## Before first submission (do once)
- [ ] Replace placeholder **icon/splash** with final branded artwork (`assets/icon.png`, `assets/splash-icon.png`) — regenerate with `node tools/assets/gen-icons.js`.
- [ ] Set the production **API base** (already `https://admin.hijamarket.com/mobile-api/v1`).
- [ ] Bump `version` in `app.json` for each release (`autoIncrement` handles the build number).
- [ ] Prepare store assets: 512×512 icon, feature graphic, phone screenshots, short/long description, **privacy policy URL** (Play requires it for finance apps).
- [ ] (Optional) Turn on **Sentry** — add `EXPO_PUBLIC_SENTRY_DSN` and follow `src/sentry.js`.

## OTA updates after launch
Once live, ship JS-only fixes without a new store build:
```bash
eas update --branch production --message "fix XYZ"
```

## Notes
- `play-service-account.json`, `*.p8` are git-ignored — never commit them.
- The current internal builds are **APKs** (`preview` profile) for sideloading; the
  store needs the **.aab** from the `production` profile.
