import { Platform } from 'react-native';
import * as SecureStore from 'expo-secure-store';
import AsyncStorage from '@react-native-async-storage/async-storage';

/**
 * Cross-platform token storage. SecureStore (Keychain/Keystore) on native,
 * AsyncStorage/localStorage on web where SecureStore is unavailable.
 */
const isWeb = Platform.OS === 'web';

export const storage = {
  async get(key) {
    try {
      return isWeb ? await AsyncStorage.getItem(key) : await SecureStore.getItemAsync(key);
    } catch {
      return null;
    }
  },
  async set(key, value) {
    try {
      if (value == null) return this.remove(key);
      return isWeb ? AsyncStorage.setItem(key, value) : SecureStore.setItemAsync(key, value);
    } catch {}
  },
  async remove(key) {
    try {
      return isWeb ? AsyncStorage.removeItem(key) : SecureStore.deleteItemAsync(key);
    } catch {}
  },
};

export const KEYS = {
  access: 'fx_access_token',
  refresh: 'fx_refresh_token',
  role: 'fx_role',
  user: 'fx_user',
  bioEnabled: 'fx_bio_enabled',     // '1' when the user opted into biometric unlock
  bioRefresh: 'fx_bio_refresh',     // refresh token guarded behind biometrics
  bioRole: 'fx_bio_role',
};
