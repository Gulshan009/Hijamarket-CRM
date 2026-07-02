import React, { useMemo } from 'react';
import { View, Text, ScrollView, TouchableOpacity, StyleSheet } from 'react-native';
import { Feather } from '@expo/vector-icons';
import { LinearGradient } from 'expo-linear-gradient';
import { radius, space, money, iconSize } from '../../theme';
import { useTheme } from '../../ThemeContext';

const ACTIONS = [
  { route: 'Funding',  icon: 'arrow-down-circle', label: 'Deposit',  accent: 'green' },
  { route: 'Withdraw', icon: 'arrow-up-circle',   label: 'Withdraw', accent: 'orange' },
  { route: 'Transfer', icon: 'repeat',            label: 'Transfer', accent: 'sky' },
  { route: 'Exchange', icon: 'refresh-cw',        label: 'Exchange', accent: 'purple' },
];

const MANAGE = [
  { route: 'SavedMethods',    icon: 'credit-card', label: 'Saved Payment Methods', sub: 'Cards, wallets & bank accounts' },
  { route: 'TransferHistory', icon: 'shuffle',     label: 'Transfer History',      sub: 'Internal transfers between accounts' },
  { route: 'Activity',        icon: 'list',        label: 'Transaction History',   sub: 'Deposits, withdrawals & adjustments' },
];

/** Full "Funds" page — balance hero, quick money actions, and account management cards. */
export default function FundsScreen({ navigation, balance = 0, accountLabel }) {
  const { colors, gradients } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);

  return (
    <ScrollView contentContainerStyle={st.scroll} showsVerticalScrollIndicator={false}>
      <LinearGradient colors={gradients.primary} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }} style={st.hero}>
        <Text style={st.heroLabel}>Total Balance</Text>
        <Text style={st.heroValue}>{money(balance)}</Text>
        {accountLabel ? <Text style={st.heroSub}>{accountLabel}</Text> : null}
        <View style={st.heroBtns}>
          <TouchableOpacity activeOpacity={0.85} style={st.heroBtn} onPress={() => navigation.navigate('Funding')}>
            <Feather name="arrow-down-circle" size={16} color="#04140F" />
            <Text style={st.heroBtnTxt}>Deposit</Text>
          </TouchableOpacity>
          <TouchableOpacity activeOpacity={0.85} style={[st.heroBtn, st.heroBtnGhost]} onPress={() => navigation.navigate('Withdraw')}>
            <Feather name="arrow-up-circle" size={16} color="#04140F" />
            <Text style={st.heroBtnTxt}>Withdraw</Text>
          </TouchableOpacity>
        </View>
      </LinearGradient>

      <Text style={st.section}>Quick Actions</Text>
      <View style={st.actions}>
        {ACTIONS.map((a) => (
          <TouchableOpacity key={a.route} activeOpacity={0.85} style={st.action} onPress={() => navigation.navigate(a.route)}>
            <View style={[st.actionIcon, { backgroundColor: colors[a.accent + 'Dim'] }]}>
              <Feather name={a.icon} size={iconSize.lg} color={colors[a.accent]} />
            </View>
            <Text style={st.actionLabel}>{a.label}</Text>
          </TouchableOpacity>
        ))}
      </View>

      <Text style={st.section}>Manage</Text>
      {MANAGE.map((m, i) => (
        <TouchableOpacity key={m.route} activeOpacity={0.85} style={[st.row, i === MANAGE.length - 1 && { marginBottom: 0 }]}
          onPress={() => navigation.navigate(m.route)}>
          <View style={st.rowIcon}>
            <Feather name={m.icon} size={iconSize.md} color={colors.primary} />
          </View>
          <View style={{ flex: 1, marginLeft: 12 }}>
            <Text style={st.rowLabel}>{m.label}</Text>
            <Text style={st.rowSub}>{m.sub}</Text>
          </View>
          <Feather name="chevron-right" size={18} color={colors.fg3} />
        </TouchableOpacity>
      ))}
    </ScrollView>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  scroll: { padding: space.lg, paddingBottom: 120 },
  hero: { borderRadius: radius.lg, padding: space.lg },
  heroLabel: { color: 'rgba(4,20,15,0.7)', fontSize: 13, fontWeight: '700' },
  heroValue: { color: '#04140F', fontSize: 34, fontWeight: '900', marginTop: 4 },
  heroSub: { color: 'rgba(4,20,15,0.6)', fontSize: 12, marginTop: 4, fontWeight: '600' },
  heroBtns: { flexDirection: 'row', gap: 10, marginTop: space.lg },
  heroBtn: { flex: 1, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8,
    backgroundColor: 'rgba(4,20,15,0.14)', borderRadius: radius.pill, paddingVertical: 12 },
  heroBtnGhost: { backgroundColor: 'rgba(4,20,15,0.08)' },
  heroBtnTxt: { color: '#04140F', fontWeight: '800', fontSize: 14 },
  section: { color: colors.fg, fontSize: 17, fontWeight: '800', marginTop: space.xl, marginBottom: space.sm },
  actions: { flexDirection: 'row', justifyContent: 'space-between' },
  action: { alignItems: 'center', width: '23%' },
  actionIcon: { width: 56, height: 56, borderRadius: radius.md, alignItems: 'center', justifyContent: 'center', marginBottom: 6 },
  actionLabel: { color: colors.fg2, fontSize: 11.5, fontWeight: '700', textAlign: 'center' },
  row: { flexDirection: 'row', alignItems: 'center', backgroundColor: colors.cardSolid, borderRadius: radius.md,
    borderWidth: 1, borderColor: colors.border, padding: space.md, marginBottom: space.sm },
  rowIcon: { width: iconSize.tileSm, height: iconSize.tileSm, borderRadius: radius.sm,
    backgroundColor: colors.accentDim, alignItems: 'center', justifyContent: 'center' },
  rowLabel: { color: colors.fg, fontWeight: '700', fontSize: 14.5 },
  rowSub: { color: colors.fg2, fontSize: 12, marginTop: 2 },
});
