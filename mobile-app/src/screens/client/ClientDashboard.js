import React, { useMemo } from 'react';
import { View, Text, ScrollView, TouchableOpacity, StyleSheet, RefreshControl } from 'react-native';
import { Feather } from '@expo/vector-icons';
import { useFetch } from '../../hooks';
import { useAuth } from '../../auth/AuthContext';
import { radius, space, money } from '../../theme';
import { useTheme } from '../../ThemeContext';
import { StatCard, NavyIcon } from '../../components/celestial';
import { Loader, ErrorState } from '../../components/ui';

export default function ClientDashboard({ navigation, onGoAccounts }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const { user } = useAuth();
  const dash = useFetch('/client/dashboard');
  const accts = useFetch('/client/accounts');
  const tx = useFetch('/client/transactions');

  if (dash.loading) return <Loader text="Loading your dashboard…" />;
  if (dash.error) return <ErrorState message={dash.error} onRetry={() => { dash.refetch(); accts.refetch(); tx.refetch(); }} />;
  const t = dash.data?.totals || {};
  const kyc = (dash.data?.kyc_status || 'none').toLowerCase();
  const accounts = accts.data || [];
  const txns = (tx.data || []).slice(0, 4);
  const name = dash.data?.greeting || user?.name || 'Trader';

  const refreshing = dash.refreshing || accts.refreshing || tx.refreshing;
  const onRefresh = () => { dash.refetch(); accts.refetch(); tx.refetch(); };

  return (
    <ScrollView
      contentContainerStyle={st.scroll}
      refreshControl={<RefreshControl refreshing={refreshing} onRefresh={onRefresh} tintColor={colors.accent} />}
    >
      {/* KYC banner */}
      {kyc !== 'approved' && (
        <View style={st.kyc}>
          <View style={st.kycIcon}><Feather name="shield" size={24} color={colors.fg2} /></View>
          <Text style={st.kycTitle}>Complete Your KYC Verification</Text>
          <Text style={st.kycSub}>Verify your identity to unlock deposits, withdrawals and full trading features.</Text>
          <TouchableOpacity style={st.kycBtn} activeOpacity={0.85} onPress={() => navigation.navigate('KycUpload')}>
            <Text style={st.kycBtnTxt}>Complete KYC</Text>
          </TouchableOpacity>
        </View>
      )}

      <Text style={st.welcome}>Welcome back, {name}!</Text>
      <Text style={st.welcomeSub}>Here's your trading account overview</Text>

      {/* 2x2 stat grid */}
      <View style={st.grid}>
        <View style={st.gridRow}>
          <StatCard icon="dollar-sign" label="Total Balance" value={money(t.balance)} sub={`Equity ${money(t.equity)}`} />
          <StatCard icon="bar-chart-2" label="Live Accounts" value={String(t.accounts ?? 0)} sub="Active Trading" />
        </View>
        <View style={st.gridRow}>
          <StatCard icon="layers" label="Open Positions" value={String(t.open_positions ?? 0)} sub="Live Now" />
          <StatCard icon="trending-up" label="Deposits" value={money(t.lifetime_deposits)} sub="Lifetime" accent={colors.green} />
        </View>
      </View>

      {/* Trading accounts */}
      <SectionHeader title="Trading Accounts" actionLabel="View All" onAction={onGoAccounts} />
      {accounts.length === 0 ? (
        <EmptyCard icon="bar-chart-2" title="No Trading Accounts"
          text="You don't have any trading accounts yet." />
      ) : (
        accounts.slice(0, 3).map((a) => (
          <TouchableOpacity key={a.id} activeOpacity={0.8} onPress={onGoAccounts} style={st.acctCard}>
            <NavyIcon name="bar-chart-2" tile={44} size={20} />
            <View style={{ flex: 1, marginLeft: 12 }}>
              <Text style={st.acctLabel}>{a.label}</Text>
              <Text style={st.acctSub}>#{a.login}{a.is_primary ? ' · Primary' : ''}</Text>
            </View>
            <Text style={st.acctBal}>{money(a.balance, a.currency)}</Text>
          </TouchableOpacity>
        ))
      )}

      {/* Recent transactions */}
      <SectionHeader title="Recent Transactions" actionLabel="View All" onAction={() => navigation.navigate('Activity')} />
      {txns.length === 0 ? (
        <EmptyCard icon="list" title="No Recent Transactions" text="Your recent transactions will appear here." />
      ) : (
        <View style={st.txCard}>
          {txns.map((x, i) => (
            <View key={x.type + x.id} style={[st.txRow, i < txns.length - 1 && st.txDivider]}>
              <NavyIcon name={x.type === 'withdrawal' ? 'arrow-up-circle' : x.type === 'transfer' ? 'repeat' : 'arrow-down-circle'}
                tile={38} size={18} bg={x.type === 'withdrawal' ? colors.orange : x.type === 'transfer' ? colors.accent : colors.green} />
              <View style={{ flex: 1, marginLeft: 12 }}>
                <Text style={st.txType}>{x.type}</Text>
                <Text style={st.txDate}>{String(x.date).slice(0, 10)}</Text>
              </View>
              <Text style={[st.txAmt, { color: x.type === 'withdrawal' ? colors.orange : colors.green }]}>
                {x.type === 'withdrawal' ? '-' : '+'}{money(x.amount, x.currency)}
              </Text>
            </View>
          ))}
        </View>
      )}
    </ScrollView>
  );
}

function SectionHeader({ title, actionLabel, onAction }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  return (
    <View style={st.sectionHead}>
      <Text style={st.sectionTitle}>{title}</Text>
      {actionLabel ? (
        <TouchableOpacity onPress={onAction}><Text style={st.sectionAction}>{actionLabel}</Text></TouchableOpacity>
      ) : null}
    </View>
  );
}

function EmptyCard({ icon, title, text }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  return (
    <View style={st.empty}>
      <Feather name={icon} size={30} color={colors.fg3} />
      <Text style={st.emptyTitle}>{title}</Text>
      <Text style={st.emptyTxt}>{text}</Text>
    </View>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  scroll: { padding: space.lg, paddingBottom: 120 },
  kyc: {
    backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border,
    padding: space.xl, alignItems: 'center', marginBottom: space.lg,
    shadowColor: '#1f2a44', shadowOpacity: 0.04, shadowRadius: 8, shadowOffset: { width: 0, height: 3 }, elevation: 1,
  },
  kycIcon: { width: 56, height: 56, borderRadius: 14, backgroundColor: colors.cardAlt, alignItems: 'center', justifyContent: 'center', marginBottom: 12 },
  kycTitle: { color: colors.fg, fontSize: 18, fontWeight: '800', textAlign: 'center' },
  kycSub: { color: colors.fg2, fontSize: 13, textAlign: 'center', marginTop: 6, lineHeight: 19 },
  kycBtn: { backgroundColor: colors.primary, borderRadius: radius.md, paddingHorizontal: 28, paddingVertical: 14, marginTop: 18 },
  kycBtnTxt: { color: '#04140F', fontWeight: '700', fontSize: 14 },

  welcome: { color: colors.fg, fontSize: 22, fontWeight: '800', marginTop: 4 },
  welcomeSub: { color: colors.fg2, fontSize: 14, marginTop: 4, marginBottom: space.lg },

  grid: { marginHorizontal: -space.xs },
  gridRow: { flexDirection: 'row' },

  sectionHead: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginTop: space.xl, marginBottom: space.sm },
  sectionTitle: { color: colors.fg, fontSize: 17, fontWeight: '800' },
  sectionAction: { color: colors.accent, fontSize: 13, fontWeight: '700' },

  acctCard: {
    flexDirection: 'row', alignItems: 'center', backgroundColor: colors.cardSolid, borderRadius: radius.md,
    borderWidth: 1, borderColor: colors.border, padding: space.md, marginBottom: space.sm,
  },
  acctLabel: { color: colors.fg, fontWeight: '700', fontSize: 15 },
  acctSub: { color: colors.fg2, fontSize: 12, marginTop: 2 },
  acctBal: { color: colors.fg, fontWeight: '800', fontSize: 15 },

  txCard: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, paddingHorizontal: space.md },
  txRow: { flexDirection: 'row', alignItems: 'center', paddingVertical: 12 },
  txDivider: { borderBottomWidth: 1, borderBottomColor: colors.border },
  txType: { color: colors.fg, fontWeight: '700', textTransform: 'capitalize' },
  txDate: { color: colors.fg3, fontSize: 12, marginTop: 2 },
  txAmt: { fontWeight: '800', fontSize: 15 },

  empty: {
    backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border,
    borderStyle: 'dashed', padding: space.xl, alignItems: 'center',
  },
  emptyTitle: { color: colors.fg, fontSize: 16, fontWeight: '700', marginTop: 12 },
  emptyTxt: { color: colors.fg2, fontSize: 13, marginTop: 4, textAlign: 'center' },
});
