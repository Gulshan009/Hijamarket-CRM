import { Platform } from 'react-native';
import Constants from 'expo-constants';
import { http } from './api';

/**
 * Push-notification helpers (Expo). Safe no-ops on web and on simulators.
 * expo-notifications/expo-device are imported lazily so a web bundle that lacks
 * native support never crashes at import time.
 */
let Notifications = null;
let Device = null;
try {
  if (Platform.OS !== 'web') {
    Notifications = require('expo-notifications');
    Device = require('expo-device');
  }
} catch {
  Notifications = null;
}

export function configureNotifications() {
  if (!Notifications) return;
  Notifications.setNotificationHandler({
    handleNotification: async () => ({
      shouldShowBanner: true,
      shouldShowList: true,
      shouldPlaySound: true,
      shouldSetBadge: false,
    }),
  });
  if (Platform.OS === 'android') {
    Notifications.setNotificationChannelAsync('default', {
      name: 'Default',
      importance: Notifications.AndroidImportance.HIGH,
      vibrationPattern: [0, 250, 250, 250],
      lightColor: '#4f8cff',
    }).catch(() => {});
  }
}

function projectId() {
  return (
    Constants?.expoConfig?.extra?.eas?.projectId ||
    Constants?.easConfig?.projectId ||
    undefined
  );
}

/** Ask permission, get the Expo push token, and register it with the backend. */
export async function registerPushToken() {
  try {
    if (!Notifications || !Device?.isDevice) return null;

    const current = await Notifications.getPermissionsAsync();
    let status = current.status;
    if (status !== 'granted') {
      status = (await Notifications.requestPermissionsAsync()).status;
    }
    if (status !== 'granted') return null;

    const pid = projectId();
    const resp = await Notifications.getExpoPushTokenAsync(pid ? { projectId: pid } : undefined);
    const token = resp?.data;
    if (!token) return null;

    await http.post('/push/register', { token, platform: Platform.OS });
    return token;
  } catch {
    return null;
  }
}

export async function unregisterPushToken(token) {
  try {
    if (token) await http.post('/push/unregister', { token });
  } catch {}
}
