import React, { useState, useMemo } from 'react';
import { View, Text, ScrollView, StyleSheet, RefreshControl, Modal, TouchableOpacity, Platform, Alert } from 'react-native';
import { Feather } from '@expo/vector-icons';
import { useFetch, invalidate } from '../../../hooks';
import { api, uuid } from '../../../api';
import { radius, space, money, statusColor } from '../../../theme';
import { useTheme } from '../../../ThemeContext';
import { NavyIcon } from '../../../components/celestial';
import { Loader, Empty, Button, Field } from '../../../components/ui';

const pct = (v) => `${Number(v || 0).toFixed(2)}%`;
const ACTIVE = ['active', 'pending', 'paused'];

export default function CopyTradingScreen() {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const ct = useFetch('/client/copytrading');
  const accounts = useFetch('/client/accounts');
  const [target, setTarget] = useState(null); // master being subscribed to
  if (ct.loading) return <Loader text="Loading copy trading…" />;
  const subs = ct.data?.subscriptions || [];
  const masters = ct.data?.masters || [];

  function confirm(title, msg, onYes) {
    Platform.OS === 'web' ? (window.confirm(`${title}\n${msg}`) && onYes())
      : Alert.alert(title, msg, [{ text: 'No' }, { text: 'Yes', onPress: onYes }]);
  }

  async function cancel(id) {
    try { await api.post(`/client/copytrading/${id}/cancel`, {}); invalidate('/client/copytrading'); ct.refetch(); }
    catch (e) { Platform.OS === 'web' ? window.alert(e.message) : Alert.alert('Error', e.message); }
  }

  return (
    <ScrollView contentContainerStyle={st.scroll}
      refreshControl={<RefreshControl refreshing={ct.refreshing} onRefresh={ct.refetch} tintColor={colors.accent} />}>
      <Text style={st.section}>My Subscriptions</Text>
      {subs.length === 0 ? <Empty icon="🔁" text="You're not copying any strategy yet" /> : subs.map((s) => (
        <View key={s.id} style={st.card}>
          <NavyIcon name="repeat" tile={44} size={20} bg={colors.accent} />
          <View style={{ flex: 1, marginLeft: 12 }}>
            <Text style={st.name}>{s.master_name || 'Strategy'}</Text>
            <Text style={st.sub}>#{s.follower_mt5_login} · {s.copy_mode || 'copy'} · x{s.lot_multiplier}</Text>
          </View>
          <View style={{ alignItems: 'flex-end', gap: 6 }}>
            <View style={[st.badge, { backgroundColor: statusColor(s.status) + '1f' }]}>
              <Text style={[st.badgeTxt, { color: statusColor(s.status) }]}>{s.status}</Text>
            </View>
            {ACTIVE.includes(s.status) ? (
              <TouchableOpacity onPress={() => confirm('Cancel subscription', 'Stop copying this strategy?', () => cancel(s.id))}>
                <Text style={st.cancel}>Cancel</Text>
              </TouchableOpacity>
            ) : null}
          </View>
        </View>
      ))}

      <Text style={st.section}>Top Strategies</Text>
      {masters.length === 0 ? <Empty icon="📈" text="No strategies available" /> : masters.map((m) => {
        const already = subs.some((s) => s.master_name === m.display_name && ACTIVE.includes(s.status));
        return (
          <View key={m.id} style={st.masterCard}>
            <View style={st.masterTop}>
              <View style={st.avatar}><Text style={st.avatarTxt}>{(m.display_name || '?').slice(0, 2).toUpperCase()}</Text></View>
              <View style={{ flex: 1, marginLeft: 12 }}>
                <Text style={st.name}>{m.display_name}</Text>
                <Text style={st.sub}>{m.strategy_type || 'strategy'} · {m.risk_level} risk</Text>
              </View>
              <View style={st.riskPill}><Text style={st.riskTxt}>{m.followers_count || 0} copiers</Text></View>
            </View>
            <View style={st.stats}>
              <Stat label="30d return" value={pct(m.return_30d_pct)} accent={Number(m.return_30d_pct) >= 0 ? colors.green : colors.red} />
              <Stat label="Win rate" value={pct(m.win_rate_pct)} />
              <Stat label="AUM" value={money(m.aum_usd)} />
            </View>
            <Button title={already ? 'Already copying' : 'Copy this strategy'} disabled={already}
              onPress={() => setTarget(m)} style={{ marginTop: space.md, height: 44, backgroundColor: colors.accent }} />
          </View>
        );
      })}

      <SubscribeModal master={target} accounts={accounts.data || []} onClose={() => setTarget(null)}
        onDone={() => { setTarget(null); invalidate('/client/copytrading'); ct.refetch(); }} />
    </ScrollView>
  );
}

function SubscribeModal({ master, accounts, onClose, onDone }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const [login, setLogin] = useState(null);
  const [mult, setMult] = useState('1.0');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const follower = accounts.find((a) => a.login === login) || accounts[0];

  async function submit() {
    setError('');
    if (!follower) { setError('You need a trading account to copy'); return; }
    const m = parseFloat(mult);
    if (!m || m <= 0) { setError('Enter a valid lot multiplier'); return; }
    setBusy(true);
    try {
      await api.post('/client/copytrading/subscribe', {
        master_profile_id: master.id, follower_mt5_login: follower.login, lot_multiplier: m,
      }, { idempotencyKey: uuid() });
      const msg = 'Subscription request submitted for review.';
      Platform.OS === 'web' ? window.alert(msg) : Alert.alert('Submitted', msg);
      onDone();
    } catch (e) { setError(e.message || 'Could not subscribe'); } finally { setBusy(false); }
  }

  return (
    <Modal visible={!!master} animationType="slide" transparent onRequestClose={onClose}>
      <View style={st.backdrop} />
      <View style={st.sheet}>
        <Text style={st.sheetTitle}>Copy {master?.display_name}</Text>
        <Text style={st.sub}>Choose which account follows this strategy.</Text>
        <View style={{ marginTop: space.md, gap: 8 }}>
          {accounts.map((a) => {
            const on = follower && a.login === follower.login;
            return (
              <TouchableOpacity key={a.id} onPress={() => setLogin(a.login)} activeOpacity={0.85}
                style={{ padding: 14, borderRadius: radius.md, borderWidth: 1, flexDirection: 'row', justifyContent: 'space-between',
                  borderColor: on ? colors.accent : colors.border, backgroundColor: on ? colors.accentDim : colors.cardSolid }}>
                <View><Text style={{ color: colors.fg, fontWeight: '700' }}>{a.label}</Text><Text style={st.sub}>#{a.login}</Text></View>
                <Text style={{ color: colors.fg, fontWeight: '800' }}>{money(a.balance)}</Text>
              </TouchableOpacity>
            );
          })}
        </View>
        <Field label="Lot multiplier" keyboardType="decimal-pad" value={mult} onChangeText={setMult} />
        {error ? <Text style={{ color: colors.red, marginBottom: 8 }}>{error}</Text> : null}
        <Button title="Subscribe" loading={busy} onPress={submit} style={{ backgroundColor: colors.accent }} />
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
  name: { color: colors.fg, fontWeight: '700', fontSize: 15 },
  sub: { color: colors.fg2, fontSize: 12, marginTop: 2 },
  badge: { paddingHorizontal: 10, paddingVertical: 4, borderRadius: radius.pill },
  badgeTxt: { fontSize: 11, fontWeight: '700', textTransform: 'capitalize' },
  cancel: { color: colors.red, fontSize: 12, fontWeight: '700' },
  masterCard: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.lg, marginBottom: space.md },
  masterTop: { flexDirection: 'row', alignItems: 'center' },
  avatar: { width: 44, height: 44, borderRadius: 22, backgroundColor: colors.accentDim, alignItems: 'center', justifyContent: 'center' },
  avatarTxt: { color: colors.accent, fontWeight: '800' },
  riskPill: { backgroundColor: colors.cardAlt, borderRadius: radius.pill, paddingHorizontal: 10, paddingVertical: 4 },
  riskTxt: { color: colors.fg2, fontSize: 11, fontWeight: '700' },
  stats: { flexDirection: 'row', marginTop: space.md },
  statLabel: { color: colors.fg3, fontSize: 11 },
  statValue: { fontSize: 15, fontWeight: '800', marginTop: 3 },
  backdrop: { ...StyleSheet.absoluteFillObject, backgroundColor: 'rgba(2,4,10,0.6)' },
  sheet: { position: 'absolute', left: 0, right: 0, bottom: 0, backgroundColor: colors.bg2, borderTopLeftRadius: 22, borderTopRightRadius: 22, padding: space.xl },
  sheetTitle: { color: colors.fg, fontSize: 20, fontWeight: '800' },
});
