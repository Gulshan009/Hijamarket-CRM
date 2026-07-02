import React, { useMemo } from 'react';
import { View, Text, ScrollView, StyleSheet, RefreshControl } from 'react-native';
import { useFetch } from '../../hooks';
import { radius, space, money } from '../../theme';
import { useTheme } from '../../ThemeContext';
import { StatCard } from '../../components/celestial';
import { Loader } from '../../components/ui';

export default function AdminDashboard({ onGoApprovals }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const { data, loading, refreshing, refetch } = useFetch('/admin/overview');
  if (loading) return <Loader text="Loading overview…" />;
  const c = data?.counts || {};
  const p = data?.pending || {};
  const today = data?.today || {};

  return (
    <ScrollView
      contentContainerStyle={st.scroll}
      refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refetch} tintColor={colors.purple} />}
    >
      <Text style={st.welcome}>Operations Overview</Text>
      <Text style={st.welcomeSub}>Today's activity and pending queues</Text>

      {/* Net flow hero */}
      <View style={st.hero}>
        <Text style={st.heroLabel}>Net flow today</Text>
        <Text style={[st.heroValue, { color: (today.net ?? 0) >= 0 ? colors.green : colors.red }]}>{money(today.net)}</Text>
        <View style={st.heroRow}>
          <Text style={st.heroMeta}>In {money(today.deposits)}</Text>
          <Text style={st.heroMeta}>· Out {money(today.withdrawals)}</Text>
        </View>
      </View>

      <Text style={st.section}>Pending queues</Text>
      <View style={st.grid}>
        <View style={st.gridRow}>
          <StatCard icon="arrow-down-circle" label="Deposits" value={String(p.deposits?.count ?? 0)} sub={money(p.deposits?.amount)} accent={colors.green} />
          <StatCard icon="arrow-up-circle" label="Withdrawals" value={String(p.withdrawals?.count ?? 0)} sub={money(p.withdrawals?.amount)} accent={colors.orange} />
        </View>
        <View style={st.gridRow}>
          <StatCard icon="shield" label="KYC Reviews" value={String(p.kyc ?? 0)} sub="Awaiting" />
          <StatCard icon="message-square" label="Open Tickets" value={String(p.open_tickets ?? 0)} sub="Support" accent={colors.purple} />
        </View>
      </View>

      <Text style={st.section}>Portfolio</Text>
      <View style={st.grid}>
        <View style={st.gridRow}>
          <StatCard icon="users" label="Clients" value={String(c.clients ?? 0)} sub={`${c.active_clients ?? 0} active`} />
          <StatCard icon="briefcase" label="IBs / Partners" value={String(c.ibs ?? 0)} sub="Partners" accent={colors.green} />
        </View>
        <View style={st.gridRow}>
          <StatCard icon="user-plus" label="Leads" value={String(c.leads ?? 0)} sub="Pipeline" accent={colors.accent} />
          <View style={{ flex: 1, margin: space.xs }} />
        </View>
      </View>
    </ScrollView>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  scroll: { padding: space.lg, paddingBottom: 120 },
  welcome: { color: colors.fg, fontSize: 22, fontWeight: '800', marginTop: 4 },
  welcomeSub: { color: colors.fg2, fontSize: 14, marginTop: 4, marginBottom: space.lg },
  hero: { backgroundColor: colors.primaryDim, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.lg },
  heroLabel: { color: colors.fg2, fontSize: 13, fontWeight: '600' },
  heroValue: { fontSize: 32, fontWeight: '900', marginTop: 4 },
  heroRow: { flexDirection: 'row', gap: 14, marginTop: 6 },
  heroMeta: { color: colors.fg2, fontSize: 13 },
  section: { color: colors.fg, fontSize: 17, fontWeight: '800', marginTop: space.xl, marginBottom: space.sm },
  grid: { marginHorizontal: -space.xs },
  gridRow: { flexDirection: 'row' },
});
