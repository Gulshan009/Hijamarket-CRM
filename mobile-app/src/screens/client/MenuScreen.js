import React, { useMemo, useState } from 'react';
import { View, Text, ScrollView, TouchableOpacity, StyleSheet } from 'react-native';
import { Feather } from '@expo/vector-icons';
import { LinearGradient } from 'expo-linear-gradient';
import { radius, space, iconSize, THEME_OPTIONS } from '../../theme';
import { useTheme } from '../../ThemeContext';
import { Sheet } from '../../components/celestial';

const TRADING = [
  { route: 'Alerts',      icon: 'bell',     label: 'Price Alerts' },
  { route: 'Calculators', icon: 'percent',  label: 'Calculators' },
  { route: 'News',        icon: 'rss',      label: 'Market News' },
  { route: 'Calendar',    icon: 'calendar', label: 'Calendar' },
  { route: 'Signals',     icon: 'zap',      label: 'Signals' },
  { route: 'CopyTrading', icon: 'copy',     label: 'Copy Trading' },
  { route: 'Pamm',        icon: 'bar-chart-2', label: 'PAMM' },
  { route: 'BecomeProvider', icon: 'users', label: 'Provider' },
];

const GROWTH = [
  { route: 'Rewards',   icon: 'gift',      label: 'Rewards' },
  { route: 'Contests',  icon: 'award',     label: 'Contests' },
  { route: 'Academy',   icon: 'book-open', label: 'Academy' },
  { route: 'Promotions', icon: 'award',    label: 'Promotions' },
  { route: 'Referral',  icon: 'gift',      label: 'Refer a Friend' },
];

const ACCOUNT = [
  { route: 'EditProfile', icon: 'user',      label: 'Personal Details' },
  { route: 'KycUpload',   icon: 'shield',    label: 'Verify Identity' },
  { route: 'Documents',   icon: 'file-text', label: 'My Documents' },
  { route: 'Security',    icon: 'lock',      label: 'Security' },
  { route: 'Notifications', icon: 'bell',    label: 'Notifications' },
  { route: 'Announcements', icon: 'volume-2', label: 'Announcements' },
];

const SUPPORT = [
  { route: 'LiveChat', icon: 'message-circle', label: 'Live Support' },
  { route: 'Tickets',  icon: 'message-square', label: 'Support Tickets' },
  { route: 'Help',     icon: 'help-circle',    label: 'Help Center' },
];

function Section({ title, items, navigation }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  return (
    <>
      <Text style={st.section}>{title}</Text>
      <View style={st.grid}>
        {items.map((it) => (
          <TouchableOpacity key={it.route} activeOpacity={0.85} style={st.tile} onPress={() => navigation.navigate(it.route)}>
            <View style={st.tileIcon}><Feather name={it.icon} size={20} color={colors.accent} /></View>
            <Text style={st.tileLabel}>{it.label}</Text>
          </TouchableOpacity>
        ))}
      </View>
    </>
  );
}

/** Full "More" page — profile header, IB entry point, grouped feature grids, and account/settings actions. */
export default function MenuScreen({ navigation, user, initials = 'U', isIb, onLogout }) {
  const { colors, gradients, mode, isLight, setMode } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const [themeSheet, setThemeSheet] = useState(false);
  const activeTheme = THEME_OPTIONS.find((t) => t.key === mode) || THEME_OPTIONS[0];

  return (
    <ScrollView contentContainerStyle={st.scroll} showsVerticalScrollIndicator={false}>
      <TouchableOpacity activeOpacity={0.85} style={st.profile} onPress={() => navigation.navigate('EditProfile')}>
        <LinearGradient colors={gradients.primary} style={st.avatar}>
          <Text style={st.avatarTxt}>{initials}</Text>
        </LinearGradient>
        <View style={{ flex: 1, marginLeft: 12 }}>
          <Text style={st.profileName}>{user?.name || 'My Account'}</Text>
          <Text style={st.profileEmail} numberOfLines={1}>{user?.email}</Text>
        </View>
        <Feather name="chevron-right" size={18} color={colors.fg3} />
      </TouchableOpacity>

      <TouchableOpacity activeOpacity={0.85} style={st.ibCard} onPress={() => navigation.navigate('IbArea')}>
        <View style={[st.ibIcon, { backgroundColor: colors.greenDim }]}>
          <Feather name="briefcase" size={22} color={colors.green} />
        </View>
        <View style={{ flex: 1, marginLeft: 12 }}>
          <Text style={st.ibTitle}>{isIb ? 'IB Dashboard' : 'Become an IB'}</Text>
          <Text style={st.ibSub}>{isIb ? 'View your partner earnings & network' : 'Refer clients and earn commission'}</Text>
        </View>
        <Feather name="chevron-right" size={18} color={colors.fg3} />
      </TouchableOpacity>

      <Section title="Trading Tools" items={TRADING} navigation={navigation} />
      <Section title="Rewards & Growth" items={GROWTH} navigation={navigation} />
      <Section title="Account" items={ACCOUNT} navigation={navigation} />
      <Section title="Support" items={SUPPORT} navigation={navigation} />

      <Text style={st.section}>Settings</Text>
      <TouchableOpacity activeOpacity={0.85} style={st.row} onPress={() => setThemeSheet(true)}>
        <View style={st.rowIcon}>
          <Feather name={isLight ? 'sun' : 'moon'} size={iconSize.md} color={colors.primary} />
        </View>
        <View style={{ flex: 1 }}>
          <Text style={st.rowLabel}>Theme</Text>
          <Text style={st.rowSub}>{activeTheme.label}</Text>
        </View>
        <View style={[st.swatch, { backgroundColor: activeTheme.colors.bg, borderColor: activeTheme.colors.borderIn }]}>
          <View style={[st.swatchDot, { backgroundColor: activeTheme.colors.primary }]} />
        </View>
        <Feather name="chevron-right" size={18} color={colors.fg3} />
      </TouchableOpacity>
      <TouchableOpacity activeOpacity={0.85} style={st.row} onPress={() => navigation.navigate('Profile')}>
        <View style={st.rowIcon}>
          <Feather name="settings" size={iconSize.md} color={colors.primary} />
        </View>
        <Text style={st.rowLabel}>Settings</Text>
        <Feather name="chevron-right" size={18} color={colors.fg3} />
      </TouchableOpacity>
      <TouchableOpacity activeOpacity={0.85} style={[st.row, { marginBottom: 0 }]} onPress={onLogout}>
        <View style={[st.rowIcon, { backgroundColor: colors.redDim }]}>
          <Feather name="log-out" size={iconSize.md} color={colors.red} />
        </View>
        <Text style={[st.rowLabel, { color: colors.red }]}>Logout</Text>
      </TouchableOpacity>

      <Sheet visible={themeSheet} title="App Theme" onClose={() => setThemeSheet(false)}>
        {THEME_OPTIONS.map((t) => {
          const on = t.key === mode;
          return (
            <TouchableOpacity key={t.key} activeOpacity={0.8} style={st.themeRow} onPress={() => { setMode(t.key); setThemeSheet(false); }}>
              <View style={[st.themePreview, { backgroundColor: t.colors.bg, borderColor: t.colors.borderIn }]}>
                <View style={[st.themePreviewBar, { backgroundColor: t.colors.cardSolid }]} />
                <View style={[st.themePreviewDot, { backgroundColor: t.colors.primary }]} />
              </View>
              <View style={{ flex: 1, marginLeft: 12 }}>
                <Text style={st.themeLabel}>{t.label}</Text>
                <Text style={st.themeSub}>{t.sub}</Text>
              </View>
              {on ? <Feather name="check-circle" size={20} color={colors.primary} /> : null}
            </TouchableOpacity>
          );
        })}
      </Sheet>
    </ScrollView>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  scroll: { padding: space.lg, paddingBottom: 120 },
  profile: { flexDirection: 'row', alignItems: 'center', backgroundColor: colors.cardSolid, borderRadius: radius.lg,
    borderWidth: 1, borderColor: colors.border, padding: space.lg },
  avatar: { width: 50, height: 50, borderRadius: 25, alignItems: 'center', justifyContent: 'center' },
  avatarTxt: { color: '#04140F', fontWeight: '800', fontSize: 18 },
  profileName: { color: colors.fg, fontSize: 16, fontWeight: '800' },
  profileEmail: { color: colors.fg2, fontSize: 12.5, marginTop: 2 },
  ibCard: { flexDirection: 'row', alignItems: 'center', backgroundColor: colors.greenDim, borderRadius: radius.lg,
    borderWidth: 1, borderColor: colors.green + '40', padding: space.lg, marginTop: space.md },
  ibIcon: { width: iconSize.tileSm, height: iconSize.tileSm, borderRadius: radius.sm, alignItems: 'center', justifyContent: 'center' },
  ibTitle: { color: colors.fg, fontSize: 15, fontWeight: '800' },
  ibSub: { color: colors.fg2, fontSize: 12, marginTop: 2 },
  section: { color: colors.fg, fontSize: 17, fontWeight: '800', marginTop: space.xl, marginBottom: space.sm },
  grid: { flexDirection: 'row', flexWrap: 'wrap', marginHorizontal: -6 },
  tile: { width: '25%', alignItems: 'center', paddingVertical: 10 },
  tileIcon: { width: 52, height: 52, borderRadius: 16, backgroundColor: colors.accentDim, alignItems: 'center', justifyContent: 'center', marginBottom: 6 },
  tileLabel: { color: colors.fg2, fontSize: 11, fontWeight: '600', textAlign: 'center' },
  row: { flexDirection: 'row', alignItems: 'center', backgroundColor: colors.cardSolid, borderRadius: radius.md,
    borderWidth: 1, borderColor: colors.border, padding: space.md, marginBottom: space.sm, gap: 12 },
  rowIcon: { width: iconSize.tileSm, height: iconSize.tileSm, borderRadius: radius.sm,
    backgroundColor: colors.accentDim, alignItems: 'center', justifyContent: 'center' },
  rowLabel: { flex: 1, color: colors.fg, fontWeight: '700', fontSize: 14.5 },
  rowSub: { color: colors.fg2, fontSize: 12, marginTop: 2 },
  swatch: { width: 28, height: 28, borderRadius: 14, borderWidth: 1.5, alignItems: 'center', justifyContent: 'center', marginRight: 10 },
  swatchDot: { width: 12, height: 12, borderRadius: 6 },
  themeRow: { flexDirection: 'row', alignItems: 'center', paddingVertical: 14,
    borderBottomWidth: 1, borderBottomColor: colors.border },
  themePreview: { width: 52, height: 52, borderRadius: radius.md, borderWidth: 1, overflow: 'hidden', justifyContent: 'flex-end', alignItems: 'flex-end', padding: 6 },
  themePreviewBar: { position: 'absolute', left: 0, right: 0, bottom: 0, height: 22 },
  themePreviewDot: { width: 12, height: 12, borderRadius: 6 },
  themeLabel: { color: colors.fg, fontWeight: '800', fontSize: 15 },
  themeSub: { color: colors.fg2, fontSize: 12, marginTop: 2 },
});
