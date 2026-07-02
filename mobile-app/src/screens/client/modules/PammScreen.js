import React, { useState, useMemo } from 'react';
import { View, Text, ScrollView, StyleSheet, RefreshControl, Modal, Platform, Alert } from 'react-native';
import { Feather } from '@expo/vector-icons';
import { useFetch, invalidate } from '../../../hooks';
import { api, uuid } from '../../../api';
import { radius, space, money, statusColor } from '../../../theme';
import { useTheme } from '../../../ThemeContext';
import { Loader, Empty, Button, Field } from '../../../components/ui';

const pct = (v) => `${Number(v || 0).toFixed(2)}%`;

export default function PammScreen() {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const { data, loading, refreshing, refetch } = useFetch('/client/pamm');
  const [fund, setFund] = useState(null);
  if (loading) return <Loader text="Loading PAMM…" />;
  const requests = data?.requests || [];
  const funds = data?.funds || [];

  return (
    <ScrollView contentContainerStyle={st.scroll}
      refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refetch} tintColor={colors.accent} />}>
      <Text style={st.section}>My PAMM Activity</Text>
      {requests.length === 0 ? <Empty icon="📊" text="No PAMM allocations yet" /> : requests.map((r) => (
        <View key={r.id} style={st.card}>
          <View style={[st.icon, { backgroundColor: r.request_type === 'withdrawal' ? colors.orange : colors.green }]}>
            <Feather name={r.request_type === 'withdrawal' ? 'arrow-up-right' : 'arrow-down-left'} size={18} color="#fff" />
          </View>
          <View style={{ flex: 1, marginLeft: 12 }}>
            <Text style={st.name}>{r.fund_name || 'PAMM Fund'}</Text>
            <Text style={st.sub}>{r.request_type} · {String(r.created_at).slice(0, 10)}</Text>
          </View>
          <View style={{ alignItems: 'flex-end' }}>
            <Text style={st.amt}>{money(r.amount, r.currency)}</Text>
            <View style={[st.badge, { backgroundColor: statusColor(r.status) + '1f' }]}>
              <Text style={[st.badgeTxt, { color: statusColor(r.status) }]}>{r.status}</Text>
            </View>
          </View>
        </View>
      ))}

      <Text style={st.section}>PAMM Funds</Text>
      {funds.length === 0 ? <Empty icon="💼" text="No PAMM funds available" /> : funds.map((f) => (
        <View key={f.id} style={st.fundCard}>
          <View style={st.fundTop}>
            <View style={st.avatar}><Text style={st.avatarTxt}>{(f.display_name || '?').slice(0, 2).toUpperCase()}</Text></View>
            <View style={{ flex: 1, marginLeft: 12 }}>
              <Text style={st.name}>{f.display_name}</Text>
              <Text style={st.sub}>{f.risk_level} risk · fee {pct(f.perf_fee_pct)}</Text>
            </View>
          </View>
          <View style={st.stats}>
            <Stat label="30d" value={pct(f.return_30d_pct)} accent={Number(f.return_30d_pct) >= 0 ? colors.green : colors.red} />
            <Stat label="Min" value={money(f.min_balance)} />
            <Stat label="AUM" value={money(f.aum_usd)} />
          </View>
          <Button title="Allocate Funds" onPress={() => setFund(f)}
            style={{ marginTop: space.md, height: 44, backgroundColor: colors.accent }} />
        </View>
      ))}

      <AllocateModal fund={fund} onClose={() => setFund(null)}
        onDone={() => { setFund(null); invalidate('/client/pamm'); refetch(); }} />
    </ScrollView>
  );
}

function AllocateModal({ fund, onClose, onDone }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const [amount, setAmount] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  async function submit() {
    setError('');
    const amt = parseFloat(amount);
    if (!amt || amt <= 0) { setError('Enter a valid amount'); return; }
    if (fund?.min_balance && amt < Number(fund.min_balance)) { setError(`Minimum is ${money(fund.min_balance)}`); return; }
    setBusy(true);
    try {
      await api.post('/client/pamm/request', {
        master_profile_id: fund.id, request_type: 'deposit', amount: amt,
      }, { idempotencyKey: uuid() });
      const msg = 'Allocation request submitted for review.';
      Platform.OS === 'web' ? window.alert(msg) : Alert.alert('Submitted', msg);
      onDone();
    } catch (e) { setError(e.message || 'Could not submit'); } finally { setBusy(false); }
  }

  return (
    <Modal visible={!!fund} animationType="slide" transparent onRequestClose={onClose}>
      <View style={st.backdrop} />
      <View style={st.sheet}>
        <Text style={st.sheetTitle}>Allocate to {fund?.display_name}</Text>
        {fund?.min_balance ? <Text style={st.sub}>Minimum allocation: {money(fund.min_balance)}</Text> : null}
        <Field label="Amount (USD)" keyboardType="decimal-pad" value={amount} onChangeText={setAmount} placeholder="0.00" />
        {error ? <Text style={{ color: colors.red, marginBottom: 8 }}>{error}</Text> : null}
        <Button title="Submit Allocation" loading={busy} onPress={submit} style={{ backgroundColor: colors.accent }} />
        <Button title="Cancel" variant="ghost" onPress={onClose} />
      </View>
    </Modal>
  );
}

function Stat({ label, value, accent }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  accent = accent ?? colors.fg;
  return (<View style={{ flex: 1 }}><Text style={st.statLabel}>{label}</Text><Text style={[st.statValue, { color: accent }]}>{value}</Text></View>);
}

const makeStyles = (colors) => StyleSheet.create({
  scroll: { padding: space.lg, paddingBottom: 40 },
  section: { color: colors.fg, fontSize: 17, fontWeight: '800', marginTop: space.md, marginBottom: space.sm },
  card: { flexDirection: 'row', alignItems: 'center', backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.md, marginBottom: space.sm },
  icon: { width: 40, height: 40, borderRadius: 11, alignItems: 'center', justifyContent: 'center' },
  name: { color: colors.fg, fontWeight: '700', fontSize: 15 },
  sub: { color: colors.fg2, fontSize: 12, marginTop: 2, textTransform: 'capitalize' },
  amt: { color: colors.fg, fontWeight: '800', fontSize: 14 },
  badge: { paddingHorizontal: 10, paddingVertical: 3, borderRadius: radius.pill, marginTop: 4 },
  badgeTxt: { fontSize: 11, fontWeight: '700', textTransform: 'capitalize' },
  fundCard: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.lg, marginBottom: space.md },
  fundTop: { flexDirection: 'row', alignItems: 'center' },
  avatar: { width: 44, height: 44, borderRadius: 22, backgroundColor: colors.accentDim, alignItems: 'center', justifyContent: 'center' },
  avatarTxt: { color: colors.accent, fontWeight: '800' },
  stats: { flexDirection: 'row', marginTop: space.md },
  statLabel: { color: colors.fg3, fontSize: 11 },
  statValue: { fontSize: 15, fontWeight: '800', marginTop: 3 },
  backdrop: { ...StyleSheet.absoluteFillObject, backgroundColor: 'rgba(2,4,10,0.6)' },
  sheet: { position: 'absolute', left: 0, right: 0, bottom: 0, backgroundColor: colors.bg2, borderTopLeftRadius: 22, borderTopRightRadius: 22, padding: space.xl },
  sheetTitle: { color: colors.fg, fontSize: 20, fontWeight: '800' },
});
