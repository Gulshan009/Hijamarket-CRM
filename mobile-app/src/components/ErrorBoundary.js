import React from 'react';
import { View, Text, TouchableOpacity, StyleSheet } from 'react-native';
import { colors, radius, space } from '../theme';
import { captureException } from '../sentry';

/**
 * Catches render-time crashes anywhere in the tree and shows a recovery screen
 * instead of a white screen. (Hook a crash reporter like Sentry into
 * componentDidCatch when a DSN is configured.)
 */
export default class ErrorBoundary extends React.Component {
  state = { error: null };

  static getDerivedStateFromError(error) { return { error }; }

  componentDidCatch(error, info) {
    // eslint-disable-next-line no-console
    console.error('[ErrorBoundary]', error, info?.componentStack);
    captureException(error, { componentStack: info?.componentStack });
  }

  reset = () => this.setState({ error: null });

  render() {
    if (!this.state.error) return this.props.children;
    return (
      <View style={s.wrap}>
        <Text style={s.emoji}>⚠️</Text>
        <Text style={s.title}>Something went wrong</Text>
        <Text style={s.msg}>An unexpected error occurred. You can try again.</Text>
        <TouchableOpacity style={s.btn} onPress={this.reset} activeOpacity={0.85}>
          <Text style={s.btnTxt}>Try Again</Text>
        </TouchableOpacity>
      </View>
    );
  }
}

const s = StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.bg, alignItems: 'center', justifyContent: 'center', padding: space.xl },
  emoji: { fontSize: 44, marginBottom: 12 },
  title: { color: colors.fg, fontSize: 20, fontWeight: '800' },
  msg: { color: colors.fg2, fontSize: 14, textAlign: 'center', marginTop: 8 },
  btn: { backgroundColor: colors.primary, borderRadius: radius.md, paddingHorizontal: 28, paddingVertical: 14, marginTop: 22 },
  btnTxt: { color: '#04140F', fontWeight: '700', fontSize: 15 },
});
