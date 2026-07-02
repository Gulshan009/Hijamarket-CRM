import React, { useMemo, useRef, useState, useEffect } from 'react';
import { View, Text, TouchableOpacity, StyleSheet, Modal, Pressable, ScrollView, Switch, Animated, Dimensions } from 'react-native';
import { Feather } from '@expo/vector-icons';
import { LinearGradient } from 'expo-linear-gradient';
import { BlurView } from 'expo-blur';
import { radius, space, money, iconSize } from '../theme';
import { useTheme } from '../ThemeContext';

/** Gradient rounded-square icon tile — the signature accent used across the UI. */
export function NavyIcon({ name, size = iconSize.lg, tile = iconSize.tile, bg, grad, color = '#04140F' }) {
  const { gradients } = useTheme();
  if (bg) {
    return (
      <View style={{ width: tile, height: tile, borderRadius: radius.md, backgroundColor: bg, alignItems: 'center', justifyContent: 'center' }}>
        <Feather name={name} size={size} color="#fff" />
      </View>
    );
  }
  return (
    <LinearGradient colors={grad || gradients.primary} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }}
      style={{ width: tile, height: tile, borderRadius: radius.md, alignItems: 'center', justifyContent: 'center' }}>
      <Feather name={name} size={size} color={color} />
    </LinearGradient>
  );
}

/** Top app bar: logo + title/account switcher (left), wallet balance + avatar (right) — flat matte surface. */
export function AppBar({ title, accountLabel, onAccountPress, balance = 0, initials = 'U', accent, onWallet }) {
  const { colors, gradients } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  const accentColor = accent || colors.accent;
  return (
    <View style={s.barWrap}>
      <BlurView intensity={50} tint={colors.glassTint} style={StyleSheet.absoluteFill} />
      <View style={[StyleSheet.absoluteFill, { backgroundColor: colors.glassFill }]} />
      <View style={s.bar}>
        <View style={s.barLeft}>
          <LinearGradient colors={gradients.primary} style={s.logo}>
            <Feather name="trending-up" size={18} color="#04140F" />
          </LinearGradient>
          {accountLabel ? (
            <TouchableOpacity style={s.barTitleWrap} onPress={onAccountPress} activeOpacity={0.7} disabled={!onAccountPress}>
              <Text style={s.barTitle}>{title}</Text>
              <View style={s.acctRow}>
                <Text style={s.acctLabel} numberOfLines={1}>{accountLabel}</Text>
                {onAccountPress ? <Feather name="chevron-down" size={13} color={colors.fg3} /> : null}
              </View>
            </TouchableOpacity>
          ) : (
            <Text style={s.barTitle}>{title}</Text>
          )}
        </View>
        <View style={s.barRight}>
          <TouchableOpacity style={s.wallet} onPress={onWallet} activeOpacity={0.7}>
            <Feather name="credit-card" size={16} color={colors.primary} />
            <Text style={s.walletTxt}>{money(balance)}</Text>
          </TouchableOpacity>
          <View style={[s.avatar, { borderColor: accentColor + '66' }]}>
            <Text style={[s.avatarTxt, { color: accentColor }]}>{initials}</Text>
          </View>
        </View>
      </View>
    </View>
  );
}

/** Floating pill bottom navigation. items: [{key,label,icon}] */
export function FloatingNav({ items, active, onPress }) {
  const { colors } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  const [navWidth, setNavWidth] = useState(0);
  const activeIndex = Math.max(0, items.findIndex((it) => it.key === active));
  const itemWidth = navWidth ? (navWidth - 16) / items.length : 0;
  const indicatorX = useRef(new Animated.Value(0)).current;
  const scales = useRef(items.map(() => new Animated.Value(1))).current;

  useEffect(() => {
    if (!navWidth) return;
    Animated.spring(indicatorX, {
      toValue: activeIndex * itemWidth,
      useNativeDriver: true,
      friction: 8,
      tension: 70,
    }).start();
  }, [activeIndex, navWidth]);

  const handlePress = (it, idx) => {
    Animated.sequence([
      Animated.timing(scales[idx], { toValue: 0.85, duration: 80, useNativeDriver: true }),
      Animated.spring(scales[idx], { toValue: 1, useNativeDriver: true, friction: 4, tension: 140 }),
    ]).start();
    onPress(it);
  };

  return (
    <View style={s.navWrap} pointerEvents="box-none">
      <View style={s.navShadow}>
        <View style={s.nav} onLayout={(e) => setNavWidth(e.nativeEvent.layout.width)}>
          <BlurView intensity={50} tint={colors.glassTint} style={StyleSheet.absoluteFill} />
          <View style={[StyleSheet.absoluteFill, { backgroundColor: colors.glassFill }]} />
          {navWidth > 0 ? (
            <Animated.View pointerEvents="none"
              style={[s.navIndicator, { width: itemWidth, transform: [{ translateX: indicatorX }] }]} />
          ) : null}
          {items.map((it, idx) => {
            const on = it.key === active;
            return (
              <TouchableOpacity key={it.key} activeOpacity={0.8} onPress={() => handlePress(it, idx)} style={s.navItem}>
                <Animated.View style={[s.navInner, { transform: [{ scale: scales[idx] }] }]}>
                  <Feather name={it.icon} size={iconSize.lg} color={on ? colors.fg : colors.fg3} />
                  <Text style={[s.navLabel, { color: on ? colors.fg : colors.fg3 }]}>{it.label}</Text>
                </Animated.View>
              </TouchableOpacity>
            );
          })}
        </View>
      </View>
    </View>
  );
}

/** Bottom sheet modal — flat matte surface with a drag handle, title + close. */
export function Sheet({ visible, title, onClose, children }) {
  const { colors } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  const screenH = Dimensions.get('window').height;
  const translateY = useRef(new Animated.Value(screenH)).current;
  const backdropOpacity = useRef(new Animated.Value(0)).current;
  const [mounted, setMounted] = useState(visible);

  useEffect(() => {
    if (visible) {
      setMounted(true);
      Animated.parallel([
        Animated.timing(backdropOpacity, { toValue: 1, duration: 220, useNativeDriver: true }),
        Animated.spring(translateY, { toValue: 0, useNativeDriver: true, friction: 9, tension: 65 }),
      ]).start();
    } else {
      Animated.parallel([
        Animated.timing(backdropOpacity, { toValue: 0, duration: 180, useNativeDriver: true }),
        Animated.timing(translateY, { toValue: screenH, duration: 220, useNativeDriver: true }),
      ]).start(() => setMounted(false));
    }
  }, [visible]);

  if (!mounted) return null;

  return (
    <Modal visible transparent animationType="none" onRequestClose={onClose}>
      <Pressable style={StyleSheet.absoluteFill} onPress={onClose}>
        <Animated.View style={[s.backdrop, { opacity: backdropOpacity }]} />
      </Pressable>
      <Animated.View style={[s.sheet, { transform: [{ translateY }] }]}>
        <BlurView intensity={50} tint={colors.glassTint} style={StyleSheet.absoluteFill} />
        <View style={[StyleSheet.absoluteFill, { backgroundColor: colors.glassFill }]} />
        <View style={s.sheetHandle} />
        <View style={s.sheetHead}>
          <Text style={s.sheetTitle}>{title}</Text>
          <TouchableOpacity onPress={onClose} hitSlop={10} style={s.sheetClose}>
            <Feather name="x" size={20} color={colors.fg2} />
          </TouchableOpacity>
        </View>
        <View style={s.sheetDivider} />
        <ScrollView style={{ maxHeight: 460 }}>{children}</ScrollView>
      </Animated.View>
    </Modal>
  );
}

export function SheetRow({ icon, label, onPress, chevron = false, danger = false, last = false }) {
  const { colors } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  return (
    <TouchableOpacity activeOpacity={0.7} onPress={onPress}
      style={[s.sheetRow, !last && { borderBottomWidth: 1, borderBottomColor: colors.border }]}>
      <View style={[s.sheetRowIcon, danger && { backgroundColor: colors.redDim }]}>
        <Feather name={icon} size={iconSize.md} color={danger ? colors.red : colors.primary} />
      </View>
      <Text style={[s.sheetRowTxt, danger && { color: colors.red }]}>{label}</Text>
      {chevron ? <Feather name="chevron-right" size={18} color={colors.fg3} /> : null}
    </TouchableOpacity>
  );
}

/** Theme toggle row for "More"/Settings menus — matches SheetRow layout. */
export function ThemeToggleRow({ last = false }) {
  const { colors, mode, toggleMode } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  return (
    <View style={[s.sheetRow, !last && { borderBottomWidth: 1, borderBottomColor: colors.border }]}>
      <View style={s.sheetRowIcon}>
        <Feather name={mode === 'light' ? 'sun' : 'moon'} size={iconSize.md} color={colors.primary} />
      </View>
      <Text style={s.sheetRowTxt}>Dark Mode</Text>
      <Switch
        value={mode === 'dark'}
        onValueChange={toggleMode}
        trackColor={{ false: colors.cardAlt, true: colors.primaryDim }}
        thumbColor={mode === 'dark' ? colors.primary : colors.fg3}
      />
    </View>
  );
}

/** Dashboard stat card: gradient icon tile, label, value, pill sublabel — flat matte surface. */
export function StatCard({ icon, label, value, sub, accent }) {
  const { colors, gradients } = useTheme();
  const s = useMemo(() => makeStyles(colors), [colors]);
  return (
    <View style={s.stat}>
      <BlurView intensity={30} tint={colors.glassTint} style={StyleSheet.absoluteFill} />
      <View style={[StyleSheet.absoluteFill, { backgroundColor: colors.glassFill }]} />
      <NavyIcon name={icon} grad={accent ? [accent, accent] : gradients.primary} />
      <Text style={s.statLabel}>{label}</Text>
      <Text style={s.statValue}>{value}</Text>
      {sub ? <View style={s.statPill}><Text style={s.statPillTxt}>{sub}</Text></View> : null}
    </View>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  barWrap: { height: 64, borderBottomWidth: 1, borderBottomColor: colors.border, overflow: 'hidden' },
  bar: { flex: 1, flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', paddingHorizontal: space.lg },
  barLeft: { flexDirection: 'row', alignItems: 'center', gap: 10, flex: 1 },
  logo: { width: 34, height: 34, borderRadius: radius.sm, alignItems: 'center', justifyContent: 'center' },
  barTitleWrap: { flex: 1 },
  barTitle: { color: colors.fg, fontSize: 18, fontWeight: '800' },
  acctRow: { flexDirection: 'row', alignItems: 'center', gap: 3, marginTop: 1 },
  acctLabel: { color: colors.fg3, fontSize: 12, fontWeight: '600' },
  barRight: { flexDirection: 'row', alignItems: 'center', gap: 12 },
  wallet: { flexDirection: 'row', alignItems: 'center', gap: 6, backgroundColor: colors.cardAlt,
    borderWidth: 1, borderColor: colors.border, borderRadius: radius.pill, paddingHorizontal: 12, paddingVertical: 6 },
  walletTxt: { color: colors.fg, fontWeight: '700', fontSize: 14 },
  avatar: { width: 38, height: 38, borderRadius: 19, alignItems: 'center', justifyContent: 'center',
    backgroundColor: colors.cardAlt, borderWidth: 1.5 },
  avatarTxt: { fontWeight: '800', fontSize: 13 },

  navWrap: { position: 'absolute', left: 0, right: 0, bottom: 0, alignItems: 'center', paddingBottom: 14 },
  navShadow: {
    width: '94%', borderRadius: radius.pill, backgroundColor: colors.bg,
    shadowColor: '#000', shadowOpacity: 0.18, shadowRadius: 14, shadowOffset: { width: 0, height: 6 }, elevation: 8,
  },
  nav: {
    flexDirection: 'row', borderRadius: radius.pill, overflow: 'hidden',
    paddingHorizontal: 8, paddingVertical: 8, justifyContent: 'space-between',
    borderWidth: 1, borderColor: colors.glassBorder,
  },
  navIndicator: { position: 'absolute', top: 8, bottom: 8, left: 8, borderRadius: radius.pill, backgroundColor: colors.cardAlt },
  navItem: { flex: 1, marginHorizontal: 2 },
  navInner: { alignItems: 'center', justifyContent: 'center', paddingVertical: 9, borderRadius: radius.pill, gap: 3 },
  navLabel: { fontSize: 11, fontWeight: '700' },

  backdrop: { ...StyleSheet.absoluteFillObject, backgroundColor: 'rgba(0,0,0,0.6)' },
  sheet: {
    position: 'absolute', left: 0, right: 0, bottom: 0, overflow: 'hidden',
    borderTopLeftRadius: radius.xl, borderTopRightRadius: radius.xl,
    paddingHorizontal: space.lg, paddingTop: space.sm, paddingBottom: 28,
    borderWidth: 1, borderColor: colors.glassBorder, borderBottomWidth: 0,
    backgroundColor: colors.cardSolid,
  },
  sheetHandle: { width: 40, height: 4, borderRadius: 2, backgroundColor: colors.borderIn, alignSelf: 'center', marginVertical: 8 },
  sheetHead: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginBottom: space.md },
  sheetTitle: { color: colors.fg, fontSize: 20, fontWeight: '800' },
  sheetClose: { width: 34, height: 34, borderRadius: 17, backgroundColor: colors.cardAlt, alignItems: 'center', justifyContent: 'center' },
  sheetDivider: { height: 1, backgroundColor: colors.border, marginBottom: 6 },
  sheetRow: { flexDirection: 'row', alignItems: 'center', paddingVertical: 14, gap: 14 },
  sheetRowIcon: { width: iconSize.tileSm, height: iconSize.tileSm, borderRadius: radius.sm,
    backgroundColor: colors.accentDim, alignItems: 'center', justifyContent: 'center' },
  sheetRowTxt: { flex: 1, color: colors.fg, fontSize: 15.5, fontWeight: '600' },

  stat: {
    flex: 1, borderRadius: radius.lg, padding: space.lg, margin: space.xs,
    borderWidth: 1, borderColor: colors.glassBorder, alignItems: 'flex-start', overflow: 'hidden',
  },
  statLabel: { color: colors.fg2, fontSize: 13, fontWeight: '600', marginTop: 12 },
  statValue: { color: colors.fg, fontSize: 22, fontWeight: '800', marginTop: 2 },
  statPill: { backgroundColor: colors.cardAlt, borderRadius: radius.sm, paddingHorizontal: 8, paddingVertical: 3, marginTop: 8 },
  statPillTxt: { color: colors.fg2, fontSize: 11, fontWeight: '700' },
});
