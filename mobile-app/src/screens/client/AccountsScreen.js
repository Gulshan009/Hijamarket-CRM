import React, { useState, useMemo } from 'react';
import { View, Text, ScrollView, TouchableOpacity, StyleSheet, RefreshControl, Platform, Alert } from 'react-native';
import { Feather } from '@expo/vector-icons';
import { useFetch } from '../../hooks';
import { radius, space, money, statusColor } from '../../theme';
import { useTheme } from '../../ThemeContext';
import { NavyIcon } from '../../components/celestial';
import { Loader, ErrorState } from '../../components/ui';

export default function AccountsScreen({ navigation }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const { data, loading, error, refreshing, refetch } = useFetch('/client/accounts');
  const [filter, setFilter] = useState('all');
  const all = data || [];
  const live = all.filter((a) => a.status === 'active');
  const demo = all.filter((a) => a.status !== 'active');
  const list = filter === 'live' ? live : filter === 'demo' ? demo : all;

  const soon = () => navigation?.navigate('CreateAccount');

  if (loading) return <Loader text="Loading accounts…" />;
  if (error) return <ErrorState message={error} onRetry={refetch} />;

  const pills = [
    { key: 'all', label: `All (${all.length})` },
    { key: 'live', label: `Live (${live.length})` },
    { key: 'demo', label: `Demo (${demo.length})` },
  ];

  return (
    <ScrollView
      contentContainerStyle={st.scroll}
      refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refetch} tintColor={colors.accent} />}
    >
      <View style={st.pills}>
        {pills.map((p) => {
          const on = p.key === filter;
          return (
            <TouchableOpacity key={p.key} activeOpacity={0.85} onPress={() => setFilter(p.key)}
              style={[st.pill, on ? st.pillOn : st.pillOff]}>
              <Text style={[st.pillTxt, { color: on ? '#04140F' : colors.fg }]}>{p.label}</Text>
            </TouchableOpacity>
          );
        })}
      </View>

      <View style={st.actions}>
        <TouchableOpacity style={st.refresh} onPress={refetch} activeOpacity={0.7}>
          <Feather name="refresh-cw" size={18} color={colors.fg} />
        </TouchableOpacity>
        <TouchableOpacity style={st.create} onPress={soon} activeOpacity={0.85}>
          <Text style={st.createTxt}>Create New Account</Text>
        </TouchableOpacity>
      </View>

      {list.length === 0 ? (
        <View style={st.empty}>
          <Feather name="bar-chart-2" size={36} color={colors.fg3} />
          <Text style={st.emptyTitle}>No Trading Accounts</Text>
          <Text style={st.emptyTxt}>You don't have any trading accounts in this view yet.</Text>
          <TouchableOpacity style={st.emptyBtn} onPress={soon} activeOpacity={0.85}>
            <Text style={st.emptyBtnTxt}>Create Your First Account</Text>
          </TouchableOpacity>
        </View>
      ) : (
        list.map((a) => (
          <TouchableOpacity key={a.id} activeOpacity={0.85} style={st.card}
            onPress={() => navigation?.navigate('AccountDetail', { account: a })}>
            <View style={st.cardTop}>
              <NavyIcon name="bar-chart-2" tile={44} size={20} />
              <View style={{ flex: 1, marginLeft: 12 }}>
                <Text style={st.cardLabel}>{a.label}</Text>
                <Text style={st.cardSub}>#{a.login}{a.is_primary ? ' · Primary' : ''}</Text>
              </View>
              <View style={[st.badge, { backgroundColor: statusColor(a.status) + '1f' }]}>
                <Text style={[st.badgeTxt, { color: statusColor(a.status) }]}>{a.live ? a.status : 'offline'}</Text>
              </View>
            </View>
            <View style={st.metrics}>
              <Metric label="Balance" value={money(a.balance, a.currency)} />
              <Metric label="Equity" value={money(a.equity, a.currency)} accent={colors.accent} />
              <Metric label="Free margin" value={money(a.marginFree, a.currency)} accent={colors.green} />
            </View>
            <Text style={{ color: colors.accent, fontSize: 12, fontWeight: '700', marginTop: 10 }}>View history & actions ›</Text>
          </TouchableOpacity>
        ))
      )}
    </ScrollView>
  );
}

function Metric({ label, value, accent }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  accent = accent ?? colors.fg;
  return (
    <View style={{ flex: 1 }}>
      <Text style={st.metricLabel}>{label}</Text>
      <Text style={[st.metricValue, { color: accent }]}>{value}</Text>
    </View>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  scroll: { padding: space.lg, paddingBottom: 120 },
  pills: { flexDirection: 'row', gap: 10, marginBottom: space.md },
  pill: { flex: 1, paddingVertical: 13, borderRadius: radius.md, alignItems: 'center' },
  pillOn: { backgroundColor: colors.primary },
  pillOff: { backgroundColor: colors.cardSolid, borderWidth: 1, borderColor: colors.border },
  pillTxt: { fontWeight: '700', fontSize: 14 },

  actions: { flexDirection: 'row', gap: 10, marginBottom: space.lg },
  refresh: { width: 50, height: 50, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, backgroundColor: colors.cardSolid, alignItems: 'center', justifyContent: 'center' },
  create: { flex: 1, height: 50, borderRadius: radius.md, backgroundColor: colors.primary, alignItems: 'center', justifyContent: 'center' },
  createTxt: { color: '#04140F', fontWeight: '700', fontSize: 15 },

  empty: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, borderStyle: 'dashed', padding: space.xxl, alignItems: 'center', marginTop: space.sm },
  emptyTitle: { color: colors.fg, fontSize: 17, fontWeight: '800', marginTop: 14 },
  emptyTxt: { color: colors.fg2, fontSize: 13, marginTop: 6, textAlign: 'center' },
  emptyBtn: { backgroundColor: colors.primary, borderRadius: radius.md, paddingHorizontal: 24, paddingVertical: 14, marginTop: 18 },
  emptyBtnTxt: { color: '#04140F', fontWeight: '700' },

  card: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.lg, marginBottom: space.md },
  cardTop: { flexDirection: 'row', alignItems: 'center' },
  cardLabel: { color: colors.fg, fontWeight: '800', fontSize: 16 },
  cardSub: { color: colors.fg2, fontSize: 12, marginTop: 2 },
  badge: { paddingHorizontal: 10, paddingVertical: 4, borderRadius: radius.pill },
  badgeTxt: { fontSize: 11, fontWeight: '700', textTransform: 'capitalize' },
  metrics: { flexDirection: 'row', marginTop: space.lg },
  metricLabel: { color: colors.fg3, fontSize: 11 },
  metricValue: { fontSize: 15, fontWeight: '700', marginTop: 3 },
});
