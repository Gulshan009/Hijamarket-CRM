import React, { useMemo } from 'react';
import { View, Text, ScrollView, TouchableOpacity, StyleSheet, RefreshControl, Share, Platform } from 'react-native';
import { Feather } from '@expo/vector-icons';
import { useFetch } from '../../hooks';
import { radius, space, money } from '../../theme';
import { useTheme } from '../../ThemeContext';
import { StatCard } from '../../components/celestial';
import { Loader } from '../../components/ui';

export default function IbDashboard({ navigation, onWithdraw }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const dash = useFetch('/ib/dashboard');
  const links = useFetch('/ib/links');
  if (dash.loading) return <Loader text="Loading partner dashboard…" />;
  const t = dash.data?.totals || {};
  const code = dash.data?.referral_code;
  const url = links.data?.default_url || '';

  async function shareLink() {
    if (!url) return;
    if (Platform.OS === 'web') { try { await navigator.clipboard.writeText(url); window.alert('Referral link copied'); } catch {} }
    else Share.share({ message: `Join HijaMarket with my referral link: ${url}` });
  }

  return (
    <ScrollView
      contentContainerStyle={st.scroll}
      refreshControl={<RefreshControl refreshing={dash.refreshing} onRefresh={() => { dash.refetch(); links.refetch(); }} tintColor={colors.green} />}
    >
      <Text style={st.welcome}>Welcome back, {dash.data?.name || 'Partner'}!</Text>
      <Text style={st.welcomeSub}>Here's your partner performance overview</Text>

      {/* Commission balance hero */}
      <View style={st.hero}>
        <Text style={st.heroLabel}>Commission balance</Text>
        <Text style={st.heroValue}>{money(t.comm_balance)}</Text>
        <View style={st.heroRow}>
          <Text style={st.heroMeta}>Earned {money(t.total_commission)}</Text>
          <Text style={st.heroMeta}>· Withdrawn {money(t.withdrawn_commission)}</Text>
        </View>
        <TouchableOpacity style={st.heroBtn} activeOpacity={0.85} onPress={() => (onWithdraw ? onWithdraw() : navigation.navigate('Earnings'))}>
          <Text style={st.heroBtnTxt}>Request Withdrawal</Text>
        </TouchableOpacity>
      </View>

      <View style={st.grid}>
        <View style={st.gridRow}>
          <StatCard icon="users" label="Referred Clients" value={String(t.clients ?? 0)} sub="Network" accent={colors.green} />
          <StatCard icon="git-branch" label="Sub-IBs" value={String(t.sub_ibs ?? 0)} sub="Partners" />
        </View>
        <View style={st.gridRow}>
          <StatCard icon="clock" label="Pending" value={money(t.pending_commission)} sub="Commission" accent={colors.orange} />
          <StatCard icon="activity" label="Total Lots" value={(t.total_lots ?? 0).toFixed(2)} sub="Volume" />
        </View>
      </View>

      <Text style={st.section}>Your referral link</Text>
      <TouchableOpacity activeOpacity={0.85} onPress={shareLink} style={st.linkCard}>
        <View style={[st.linkIcon, { backgroundColor: colors.green }]}>
          <Feather name="link" size={20} color="#fff" />
        </View>
        <View style={{ flex: 1, marginLeft: 12 }}>
          <Text style={st.linkCode}>{code}</Text>
          <Text style={st.linkUrl} numberOfLines={1}>{url}</Text>
        </View>
        <View style={st.shareBtn}><Text style={st.shareTxt}>Share</Text></View>
      </TouchableOpacity>
    </ScrollView>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  scroll: { padding: space.lg, paddingBottom: 120 },
  welcome: { color: colors.fg, fontSize: 22, fontWeight: '800', marginTop: 4 },
  welcomeSub: { color: colors.fg2, fontSize: 14, marginTop: 4, marginBottom: space.lg },
  hero: {
    backgroundColor: colors.greenDim, borderRadius: radius.md, borderWidth: 1, borderColor: colors.green + '40',
    padding: space.lg, marginBottom: space.sm,
  },
  heroLabel: { color: colors.fg2, fontSize: 13, fontWeight: '600' },
  heroValue: { color: colors.fg, fontSize: 32, fontWeight: '900', marginTop: 4 },
  heroRow: { flexDirection: 'row', gap: 14, marginTop: 6 },
  heroMeta: { color: colors.fg2, fontSize: 13 },
  heroBtn: { backgroundColor: colors.green, borderRadius: radius.md, paddingVertical: 13, alignItems: 'center', marginTop: space.md },
  heroBtnTxt: { color: '#fff', fontWeight: '700', fontSize: 14 },
  grid: { marginHorizontal: -space.xs, marginTop: space.sm },
  gridRow: { flexDirection: 'row' },
  section: { color: colors.fg, fontSize: 17, fontWeight: '800', marginTop: space.xl, marginBottom: space.sm },
  linkCard: { flexDirection: 'row', alignItems: 'center', backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.md },
  linkIcon: { width: 44, height: 44, borderRadius: 12, alignItems: 'center', justifyContent: 'center' },
  linkCode: { color: colors.green, fontWeight: '800', fontSize: 15 },
  linkUrl: { color: colors.fg2, fontSize: 12, marginTop: 2 },
  shareBtn: { backgroundColor: colors.greenDim, borderRadius: radius.pill, paddingHorizontal: 16, paddingVertical: 8 },
  shareTxt: { color: colors.green, fontWeight: '700' },
});
