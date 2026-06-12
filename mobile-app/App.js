import React, { useEffect } from 'react';
import { StatusBar } from 'expo-status-bar';
import { SafeAreaProvider } from 'react-native-safe-area-context';
import { AuthProvider } from './src/auth/AuthContext';
import { I18nProvider } from './src/i18n';
import RootNavigator from './src/navigation/RootNavigator';
import { configureNotifications } from './src/push';
import ErrorBoundary from './src/components/ErrorBoundary';
import { initSentry } from './src/sentry';
import { track } from './src/analytics';
import OfflineBanner from './src/components/OfflineBanner';

initSentry();

export default function App() {
  useEffect(() => {
    configureNotifications();
    track('app_open');
  }, []);

  return (
    <ErrorBoundary>
      <SafeAreaProvider>
        <I18nProvider>
          <AuthProvider>
            <StatusBar style="dark" />
            <OfflineBanner />
            <RootNavigator />
          </AuthProvider>
        </I18nProvider>
      </SafeAreaProvider>
    </ErrorBoundary>
  );
}
