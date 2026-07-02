import React, { useEffect, useState, useMemo } from 'react';
import { View, Text, StyleSheet, Platform } from 'react-native';
import { useTheme } from '../ThemeContext';

/**
 * Thin banner shown when the device loses connectivity. Uses NetInfo on native;
 * navigator.onLine on web. Safe no-op if NetInfo isn't available.
 */
export default function OfflineBanner() {
  const { colors } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  const [offline, setOffline] = useState(false);

  useEffect(() => {
    if (Platform.OS === 'web') {
      const update = () => setOffline(typeof navigator !== 'undefined' && navigator.onLine === false);
      update();
      window.addEventListener('online', update);
      window.addEventListener('offline', update);
      return () => { window.removeEventListener('online', update); window.removeEventListener('offline', update); };
    }
    let unsub = () => {};
    try {
      const NetInfo = require('@react-native-community/netinfo').default;
      unsub = NetInfo.addEventListener((state) => setOffline(state.isConnected === false));
    } catch {}
    return () => unsub();
  }, []);

  if (!offline) return null;
  return (
    <View style={s.bar}>
      <Text style={s.txt}>⚠ No internet connection</Text>
    </View>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  bar: { backgroundColor: colors.red, paddingTop: Platform.OS === 'ios' ? 50 : 8, paddingBottom: 8, alignItems: 'center', zIndex: 100 },
  txt: { color: '#fff', fontWeight: '700', fontSize: 12 },
});
