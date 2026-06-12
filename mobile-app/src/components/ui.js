import React from 'react';
import {
  View, Text, TouchableOpacity, ActivityIndicator, TextInput,
  StyleSheet, ScrollView, RefreshControl, Platform,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { colors, radius, space, statusColor } from '../theme';

export function Screen({ children, refreshing, onRefresh, scroll = true, style }) {
  const body = scroll ? (
    <ScrollView
      contentContainerStyle={[{ padding: space.lg, paddingBottom: 100 }, style]}
      refreshControl={
        onRefresh ? (
          <RefreshControl refreshing={!!refreshing} onRefresh={onRefresh} tintColor={colors.primary} />
        ) : undefined
      }
      keyboardShouldPersistTaps="handled"
    >
      {children}
    </ScrollView>
  ) : (
    <View style={[{ flex: 1, padding: space.lg }, style]}>{children}</View>
  );
  return <SafeAreaView style={s.screen} edges={['top', 'left', 'right']}>{body}</SafeAreaView>;
}

export function Card({ children, style }) {
  return <View style={[s.card, style]}>{children}</View>;
}

export function Title({ children, style }) {
  return <Text style={[s.title, style]}>{children}</Text>;
}
export function Subtle({ children, style }) {
  return <Text style={[s.subtle, style]}>{children}</Text>;
}

export function Button({ title, onPress, loading, disabled, variant = 'primary', icon, style }) {
  const bg = variant === 'primary' ? colors.primary
    : variant === 'danger' ? colors.red
    : variant === 'ghost' ? 'transparent' : colors.cardAlt;
  const fg = variant === 'ghost' ? colors.fg2 : '#fff';
  return (
    <TouchableOpacity
      activeOpacity={0.85}
      onPress={onPress}
      disabled={disabled || loading}
      style={[s.btn, { backgroundColor: bg, opacity: disabled ? 0.5 : 1,
        borderWidth: variant === 'ghost' ? 1 : 0, borderColor: colors.border }, style]}
    >
      {loading ? <ActivityIndicator color={fg} /> :
        <Text style={[s.btnTxt, { color: fg }]}>{icon ? icon + '  ' : ''}{title}</Text>}
    </TouchableOpacity>
  );
}

export function Field({ label, error, ...props }) {
  return (
    <View style={{ marginBottom: space.md }}>
      {label ? <Text style={s.label}>{label}</Text> : null}
      <TextInput
        placeholderTextColor={colors.fg3}
        style={[s.input, error && { borderColor: colors.red }]}
        {...props}
      />
      {error ? <Text style={s.err}>{error}</Text> : null}
    </View>
  );
}

export function Badge({ label, tone }) {
  const c = tone || statusColor(label);
  return (
    <View style={[s.badge, { backgroundColor: c + '22', borderColor: c + '55' }]}>
      <Text style={[s.badgeTxt, { color: c }]}>{String(label || '').replace(/_/g, ' ')}</Text>
    </View>
  );
}

export function StatTile({ label, value, sub, accent = colors.primary, flex = 1 }) {
  return (
    <Card style={{ flex, margin: space.xs, minWidth: 140 }}>
      <Text style={s.statLabel}>{label}</Text>
      <Text style={[s.statValue, { color: accent }]} numberOfLines={1} adjustsFontSizeToFit>
        {value}
      </Text>
      {sub ? <Text style={s.statSub}>{sub}</Text> : null}
    </Card>
  );
}

export function Row({ left, right, sub, onPress, accent }) {
  const Wrap = onPress ? TouchableOpacity : View;
  return (
    <Wrap activeOpacity={0.7} onPress={onPress} style={s.row}>
      <View style={{ flex: 1 }}>
        <Text style={s.rowLeft}>{left}</Text>
        {sub ? <Text style={s.rowSub}>{sub}</Text> : null}
      </View>
      {right != null ? (
        typeof right === 'string' || typeof right === 'number'
          ? <Text style={[s.rowRight, accent && { color: accent }]}>{right}</Text>
          : right
      ) : null}
    </Wrap>
  );
}

export function Loader({ text }) {
  return (
    <View style={s.center}>
      <ActivityIndicator size="large" color={colors.primary} />
      {text ? <Text style={[s.subtle, { marginTop: 12 }]}>{text}</Text> : null}
    </View>
  );
}

export function Empty({ icon = '📭', text = 'Nothing here yet' }) {
  return (
    <View style={[s.center, { paddingVertical: 48 }]}>
      <Text style={{ fontSize: 40, marginBottom: 8 }}>{icon}</Text>
      <Text style={s.subtle}>{text}</Text>
    </View>
  );
}

/** Couldn't-load state with a Retry button (distinct from an empty list). */
export function ErrorState({ message = "Couldn't load this", onRetry }) {
  return (
    <View style={[s.center, { padding: space.xl }]}>
      <Text style={{ fontSize: 38, marginBottom: 10 }}>📡</Text>
      <Text style={[s.title, { fontSize: 17, textAlign: 'center' }]}>Something went wrong</Text>
      <Text style={[s.subtle, { textAlign: 'center', marginTop: 6 }]}>{message}</Text>
      {onRetry ? <Button title="Retry" onPress={onRetry} style={{ marginTop: 18, paddingHorizontal: 32 }} /> : null}
    </View>
  );
}

export function SectionHeader({ children }) {
  return <Text style={s.section}>{children}</Text>;
}

const s = StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.bg },
  center: { alignItems: 'center', justifyContent: 'center', flex: 1 },
  card: {
    backgroundColor: colors.card, borderRadius: radius.md, padding: space.lg,
    borderWidth: 1, borderColor: colors.border,
    shadowColor: '#1f2a44', shadowOpacity: 0.05, shadowRadius: 10,
    shadowOffset: { width: 0, height: 3 }, elevation: 1,
  },
  title: { color: colors.fg, fontSize: 22, fontWeight: '800', letterSpacing: -0.3 },
  subtle: { color: colors.fg2, fontSize: 13 },
  section: { color: colors.fg2, fontSize: 12, fontWeight: '700', textTransform: 'uppercase',
    letterSpacing: 1, marginTop: space.lg, marginBottom: space.sm },
  btn: { height: 50, borderRadius: radius.md, alignItems: 'center', justifyContent: 'center',
    paddingHorizontal: space.lg },
  btnTxt: { fontWeight: '700', fontSize: 15 },
  label: { color: colors.fg2, fontSize: 13, marginBottom: 6, fontWeight: '600' },
  input: {
    backgroundColor: colors.bg2, borderWidth: 1, borderColor: colors.borderIn,
    borderRadius: radius.md, paddingHorizontal: 14, paddingVertical: Platform.OS === 'ios' ? 14 : 11,
    color: colors.fg, fontSize: 15,
  },
  err: { color: colors.red, fontSize: 12, marginTop: 4 },
  badge: { paddingHorizontal: 10, paddingVertical: 3, borderRadius: radius.pill, borderWidth: 1,
    alignSelf: 'flex-start' },
  badgeTxt: { fontSize: 11, fontWeight: '700', textTransform: 'capitalize' },
  statLabel: { color: colors.fg2, fontSize: 12, fontWeight: '600' },
  statValue: { fontSize: 22, fontWeight: '800', marginTop: 6 },
  statSub: { color: colors.fg3, fontSize: 11, marginTop: 2 },
  row: { flexDirection: 'row', alignItems: 'center', paddingVertical: 14,
    borderBottomWidth: 1, borderBottomColor: colors.border },
  rowLeft: { color: colors.fg, fontSize: 15, fontWeight: '600' },
  rowSub: { color: colors.fg2, fontSize: 12, marginTop: 2 },
  rowRight: { color: colors.fg, fontSize: 15, fontWeight: '700' },
});

export { s as uiStyles };
