import React, { useMemo } from 'react';
import {
  View, Text, TouchableOpacity, ActivityIndicator, TextInput,
  StyleSheet, ScrollView, RefreshControl, Platform,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { BlurView } from 'expo-blur';
import { LinearGradient } from 'expo-linear-gradient';
import { radius, space, iconSize } from '../theme';
import { useTheme } from '../ThemeContext';

/** Full-screen gradient canvas used by every page. */
export function Screen({ children, refreshing, onRefresh, scroll = true, style }) {
  const { colors, gradients } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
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
  return (
    <View style={s.screen}>
      <LinearGradient colors={gradients.screen} style={StyleSheet.absoluteFill} />
      <SafeAreaView style={{ flex: 1 }} edges={['top', 'left', 'right']}>{body}</SafeAreaView>
    </View>
  );
}

/** Flat matte card — solid surface with a hairline border. Pass `glass` for a frosted glassmorphism surface. */
export function Card({ children, style, glass }) {
  const { colors } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  return (
    <View style={[s.cardOuter, glass && s.cardOuterGlass, style]}>
      {glass ? (
        <>
          <BlurView intensity={40} tint={colors.glassTint} style={StyleSheet.absoluteFill} />
          <View style={[StyleSheet.absoluteFill, { backgroundColor: colors.glassFill }]} />
        </>
      ) : null}
      <View style={s.cardInner}>{children}</View>
    </View>
  );
}

export function Title({ children, style }) {
  const { colors } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  return <Text style={[s.title, style]}>{children}</Text>;
}
export function Subtle({ children, style }) {
  const { colors } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  return <Text style={[s.subtle, style]}>{children}</Text>;
}

/**
 * Premium button.
 * variant: primary (gradient + glow) | secondary (glass) | ghost (outline) | danger (gradient red)
 */
export function Button({ title, onPress, loading, disabled, variant = 'primary', icon, style }) {
  const { colors, gradients } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  const content = loading ? (
    <ActivityIndicator color={variant === 'ghost' ? colors.fg2 : '#04140F'} />
  ) : (
    <Text style={[s.btnTxt, { color: variant === 'ghost' ? colors.fg2 : variant === 'secondary' ? colors.fg : '#04140F' }]}>
      {icon ? icon + '  ' : ''}{title}
    </Text>
  );

  if (variant === 'primary' || variant === 'danger') {
    const grad = variant === 'danger' ? gradients.red : gradients.primary;
    return (
      <TouchableOpacity activeOpacity={0.85} onPress={onPress} disabled={disabled || loading}
        style={[{ opacity: disabled ? 0.5 : 1 }, style]}>
        <LinearGradient colors={grad} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }}
          style={[s.btn, variant === 'primary' ? s.btnGlow : s.btnGlowDanger]}>
          {content}
        </LinearGradient>
      </TouchableOpacity>
    );
  }

  return (
    <TouchableOpacity
      activeOpacity={0.85}
      onPress={onPress}
      disabled={disabled || loading}
      style={[s.btn, s.btnGlass, variant === 'ghost' && s.btnGhost, { opacity: disabled ? 0.5 : 1 }, style]}
    >
      {content}
    </TouchableOpacity>
  );
}

export function Field({ label, error, ...props }) {
  const { colors } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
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
  const { colors, statusColor } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  const c = tone || statusColor(label);
  return (
    <View style={[s.badge, { backgroundColor: c + '22', borderColor: c + '55' }]}>
      <Text style={[s.badgeTxt, { color: c }]}>{String(label || '').replace(/_/g, ' ')}</Text>
    </View>
  );
}

/** Icon tile with a gradient fill — the signature accent used across the UI. */
export function IconTile({ name, Icon, size = iconSize.md, tile = iconSize.tile, colorsGrad, color = '#04140F' }) {
  const { gradients } = useTheme();
  const I = Icon || require('@expo/vector-icons').Feather;
  return (
    <LinearGradient colors={colorsGrad || gradients.primary} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }}
      style={{ width: tile, height: tile, borderRadius: radius.md, alignItems: 'center', justifyContent: 'center' }}>
      <I name={name} size={size} color={color} />
    </LinearGradient>
  );
}

export function StatTile({ label, value, sub, accent, flex = 1 }) {
  const { colors } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  return (
    <Card style={{ flex, margin: space.xs, minWidth: 140 }}>
      <Text style={s.statLabel}>{label}</Text>
      <Text style={[s.statValue, { color: accent || colors.primary }]} numberOfLines={1} adjustsFontSizeToFit>
        {value}
      </Text>
      {sub ? <Text style={s.statSub}>{sub}</Text> : null}
    </Card>
  );
}

export function Row({ left, right, sub, onPress, accent }) {
  const { colors } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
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
  const { colors } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  return (
    <View style={s.center}>
      <ActivityIndicator size="large" color={colors.primary} />
      {text ? <Text style={[s.subtle, { marginTop: 12 }]}>{text}</Text> : null}
    </View>
  );
}

export function Empty({ icon = '📭', text = 'Nothing here yet' }) {
  const { colors } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  return (
    <View style={[s.center, { paddingVertical: 48 }]}>
      <Text style={{ fontSize: 40, marginBottom: 8 }}>{icon}</Text>
      <Text style={s.subtle}>{text}</Text>
    </View>
  );
}

/** Couldn't-load state with a Retry button (distinct from an empty list). */
export function ErrorState({ message = "Couldn't load this", onRetry }) {
  const { colors } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  return (
    <View style={[s.center, { padding: space.xl }]}>
      <Text style={{ fontSize: 38, marginBottom: 10 }}>📡</Text>
      <Text style={[s.title, { fontSize: 17, textAlign: 'center' }]}>Something went wrong</Text>
      <Text style={[s.subtle, { textAlign: 'center', marginTop: 6 }]}>{message}</Text>
      {onRetry ? <Button title="Retry" onPress={onRetry} style={{ marginTop: 18, alignSelf: 'center', minWidth: 140 }} /> : null}
    </View>
  );
}

export function SectionHeader({ children }) {
  const { colors } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  return <Text style={s.section}>{children}</Text>;
}

const makeStyles = (colors) => StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.bg },
  center: { alignItems: 'center', justifyContent: 'center', flex: 1 },

  cardOuter: {
    borderRadius: radius.lg, borderWidth: 1, borderColor: colors.border,
    overflow: 'hidden', backgroundColor: colors.cardSolid,
  },
  cardOuterGlass: { backgroundColor: 'transparent', borderColor: colors.glassBorder },
  cardInner: { padding: space.lg },

  title: { color: colors.fg, fontSize: 23, fontWeight: '800', letterSpacing: -0.3 },
  subtle: { color: colors.fg2, fontSize: 13 },
  section: { color: colors.fg2, fontSize: 12, fontWeight: '700', textTransform: 'uppercase',
    letterSpacing: 1.2, marginTop: space.lg, marginBottom: space.sm },

  btn: { height: 46, borderRadius: radius.pill, alignItems: 'center', justifyContent: 'center',
    paddingHorizontal: space.lg, flexDirection: 'row' },
  btnGlow: { shadowColor: colors.primary, shadowOpacity: 0.14, shadowRadius: 8, shadowOffset: { width: 0, height: 3 }, elevation: 2 },
  btnGlowDanger: { shadowColor: colors.red, shadowOpacity: 0.12, shadowRadius: 8, shadowOffset: { width: 0, height: 3 }, elevation: 2 },
  btnGlass: { backgroundColor: colors.cardAlt },
  btnGhost: { backgroundColor: 'transparent', borderWidth: 1, borderColor: colors.borderIn },
  btnTxt: { fontWeight: '800', fontSize: 14, letterSpacing: 0.2 },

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

export { makeStyles as uiStyles };
