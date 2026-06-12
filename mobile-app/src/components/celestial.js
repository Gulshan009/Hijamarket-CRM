import React from 'react';
import { View, Text, TouchableOpacity, StyleSheet, Modal, Pressable, ScrollView } from 'react-native';
import { Feather } from '@expo/vector-icons';
import { colors, radius, space, money } from '../theme';

/** Navy rounded-square icon tile (the signature accent used across the UI). */
export function NavyIcon({ name, size = 24, tile = 52, bg = colors.primary, color = '#fff' }) {
  return (
    <View style={{ width: tile, height: tile, borderRadius: 14, backgroundColor: bg, alignItems: 'center', justifyContent: 'center' }}>
      <Feather name={name} size={size} color={color} />
    </View>
  );
}

/** Top app bar: logo + title (left), wallet balance + avatar (right). */
export function AppBar({ title, balance = 0, initials = 'U', accent = colors.accent, onWallet }) {
  return (
    <View style={s.bar}>
      <View style={s.barLeft}>
        <View style={[s.logo, { backgroundColor: colors.primary }]}>
          <Feather name="trending-up" size={16} color="#fff" />
        </View>
        <Text style={s.barTitle}>{title}</Text>
      </View>
      <View style={s.barRight}>
        <TouchableOpacity style={s.wallet} onPress={onWallet} activeOpacity={0.7}>
          <Feather name="credit-card" size={16} color={colors.fg2} />
          <Text style={s.walletTxt}>{money(balance)}</Text>
        </TouchableOpacity>
        <View style={[s.avatar, { backgroundColor: accent + '22' }]}>
          <Text style={[s.avatarTxt, { color: accent }]}>{initials}</Text>
        </View>
      </View>
    </View>
  );
}

/** Floating pill bottom navigation. items: [{key,label,icon}] */
export function FloatingNav({ items, active, onPress, accent = colors.accent }) {
  return (
    <View style={s.navWrap} pointerEvents="box-none">
      <View style={s.nav}>
        {items.map((it) => {
          const on = it.key === active;
          return (
            <TouchableOpacity key={it.key} activeOpacity={0.8} onPress={() => onPress(it)} style={s.navItem}>
              <View style={[s.navInner, on && { backgroundColor: colors.cardAlt }]}>
                <Feather name={it.icon} size={20} color={on ? colors.fg : colors.fg3} />
                <Text style={[s.navLabel, { color: on ? colors.fg : colors.fg3 }]}>{it.label}</Text>
              </View>
            </TouchableOpacity>
          );
        })}
      </View>
    </View>
  );
}

/** Bottom sheet modal with a title + close, and arbitrary rows as children. */
export function Sheet({ visible, title, onClose, children }) {
  return (
    <Modal visible={visible} transparent animationType="slide" onRequestClose={onClose}>
      <Pressable style={s.backdrop} onPress={onClose} />
      <View style={s.sheet}>
        <View style={s.sheetHead}>
          <Text style={s.sheetTitle}>{title}</Text>
          <TouchableOpacity onPress={onClose} hitSlop={10}><Feather name="x" size={22} color={colors.fg2} /></TouchableOpacity>
        </View>
        <View style={s.sheetDivider} />
        <ScrollView style={{ maxHeight: 460 }}>{children}</ScrollView>
      </View>
    </Modal>
  );
}

export function SheetRow({ icon, label, onPress, chevron = false, danger = false, last = false }) {
  return (
    <TouchableOpacity activeOpacity={0.7} onPress={onPress}
      style={[s.sheetRow, !last && { borderBottomWidth: 1, borderBottomColor: colors.border }]}>
      <Feather name={icon} size={20} color={danger ? colors.red : colors.fg} style={{ width: 30 }} />
      <Text style={[s.sheetRowTxt, danger && { color: colors.red }]}>{label}</Text>
      {chevron ? <Feather name="chevron-right" size={18} color={colors.fg3} /> : null}
    </TouchableOpacity>
  );
}

/** Dashboard stat card: navy icon, label, value, gray pill sublabel. */
export function StatCard({ icon, label, value, sub, accent = colors.primary }) {
  return (
    <View style={s.stat}>
      <NavyIcon name={icon} bg={accent} />
      <Text style={s.statLabel}>{label}</Text>
      <Text style={s.statValue}>{value}</Text>
      {sub ? <View style={s.statPill}><Text style={s.statPillTxt}>{sub}</Text></View> : null}
    </View>
  );
}

const s = StyleSheet.create({
  bar: {
    height: 58, flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between',
    paddingHorizontal: space.lg, backgroundColor: '#fff',
    borderBottomWidth: 1, borderBottomColor: colors.border,
  },
  barLeft: { flexDirection: 'row', alignItems: 'center', gap: 10 },
  logo: { width: 30, height: 30, borderRadius: 9, alignItems: 'center', justifyContent: 'center' },
  barTitle: { color: colors.fg, fontSize: 18, fontWeight: '800' },
  barRight: { flexDirection: 'row', alignItems: 'center', gap: 12 },
  wallet: { flexDirection: 'row', alignItems: 'center', gap: 6 },
  walletTxt: { color: colors.fg, fontWeight: '700', fontSize: 14 },
  avatar: { width: 36, height: 36, borderRadius: 18, alignItems: 'center', justifyContent: 'center' },
  avatarTxt: { fontWeight: '800', fontSize: 13 },

  navWrap: { position: 'absolute', left: 0, right: 0, bottom: 0, alignItems: 'center', paddingBottom: 14 },
  nav: {
    flexDirection: 'row', backgroundColor: '#fff', borderRadius: radius.pill,
    paddingHorizontal: 8, paddingVertical: 8, width: '92%', justifyContent: 'space-between',
    shadowColor: '#1f2a44', shadowOpacity: 0.12, shadowRadius: 16, shadowOffset: { width: 0, height: 6 }, elevation: 8,
    borderWidth: 1, borderColor: colors.border,
  },
  navItem: { flex: 1 },
  navInner: { alignItems: 'center', justifyContent: 'center', paddingVertical: 8, borderRadius: radius.pill, gap: 2 },
  navLabel: { fontSize: 11, fontWeight: '600' },

  backdrop: { ...StyleSheet.absoluteFillObject, backgroundColor: 'rgba(17,24,39,0.45)' },
  sheet: {
    position: 'absolute', left: 0, right: 0, bottom: 0, backgroundColor: '#fff',
    borderTopLeftRadius: 22, borderTopRightRadius: 22, paddingHorizontal: space.lg, paddingTop: space.lg, paddingBottom: 28,
  },
  sheetHead: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginBottom: space.md },
  sheetTitle: { color: colors.fg, fontSize: 20, fontWeight: '800' },
  sheetDivider: { height: 1, backgroundColor: colors.border, marginBottom: 6 },
  sheetRow: { flexDirection: 'row', alignItems: 'center', paddingVertical: 18, gap: 14 },
  sheetRowTxt: { flex: 1, color: colors.fg, fontSize: 16, fontWeight: '600' },

  stat: {
    flex: 1, backgroundColor: '#fff', borderRadius: radius.md, padding: space.lg, margin: space.xs,
    borderWidth: 1, borderColor: colors.border, alignItems: 'flex-start',
    shadowColor: '#1f2a44', shadowOpacity: 0.04, shadowRadius: 8, shadowOffset: { width: 0, height: 3 }, elevation: 1,
  },
  statLabel: { color: colors.fg2, fontSize: 13, fontWeight: '600', marginTop: 12 },
  statValue: { color: colors.fg, fontSize: 22, fontWeight: '800', marginTop: 2 },
  statPill: { backgroundColor: colors.cardAlt, borderRadius: radius.sm, paddingHorizontal: 8, paddingVertical: 3, marginTop: 8 },
  statPillTxt: { color: colors.fg2, fontSize: 11, fontWeight: '700' },
});
