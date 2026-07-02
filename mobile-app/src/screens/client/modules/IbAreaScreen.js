import React, { useState, useMemo } from 'react';
import { View, Text, ScrollView, TouchableOpacity, StyleSheet, RefreshControl, Share, Platform, Modal, Alert } from 'react-native';
import { Feather } from '@expo/vector-icons';
import { useFetch, invalidate } from '../../../hooks';
import { api, uuid } from '../../../api';
import { radius, space, money, statusColor } from '../../../theme';
import { useTheme } from '../../../ThemeContext';
import { StatCard } from '../../../components/celestial';
import { Loader, Empty, Button, Field, Badge } from '../../../components/ui';

const TOOLS = [
  { route: 'IbCommissions', icon: 'dollar-sign', label: 'Commissions' },
  { route: 'IbActivity',    icon: 'activity',    label: 'Client Activity' },
  { route: 'IbLinks',       icon: 'link',        label: 'Referral Links' },
  { route: 'IbCalculator',  icon: 'percent',     label: 'Calculator' },
  { route: 'IbReports',     icon: 'bar-chart-2', label: 'Reports' },
  { route: 'IbMaterials',   icon: 'image',       label: 'Marketing' },
  { route: 'IbWithdrawals', icon: 'credit-card', label: 'Withdrawals' },
];

/** IB Dashboard, folded into the client app (visible when the client is an IB). */
export default function IbAreaScreen({ navigation }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const ib = useFetch('/client/ib');
  const net = useFetch('/client/ib/network');
  const [wd, setWd] = useState(false);
  const [applying, setApplying] = useState(false);
  const [applyError, setApplyError] = useState('');
  if (ib.loading) return <Loader text="Loading partner dashboard…" />;

  async function applyForIb() {
    setApplyError('');
    setApplying(true);
    try {
      await api.post('/client/ib/apply', {});
      invalidate('/client/ib');
      ib.refetch();
    } catch (e) { setApplyError(e.message); } finally { setApplying(false); }
  }

  if (!ib.data?.is_ib) {
    return (
      <ScrollView contentContainerStyle={st.scroll}>
        <View style={st.hero}>
          <Feather name="users" size={26} color={colors.green} />
          <Text style={st.heroTitle}>Become an Introducing Broker</Text>
          <Text style={st.heroSub}>Refer clients with your unique link and earn commission on their trading volume.</Text>
        </View>
        {applyError ? <Text style={{ color: colors.red, fontWeight: '600', marginBottom: space.sm }}>{applyError}</Text> : null}
        <Button title="Apply to Become an IB" loading={applying} onPress={applyForIb} style={{ backgroundColor: colors.green }} />
      </ScrollView>
    );
  }

  const t = ib.data.totals || {};
  const clients = net.data?.clients || [];
  const subs = net.data?.sub_ibs || [];
  const pending = ib.data.status === 'pending';

  async function shareLink() {
    const url = ib.data.referral_url;
    if (!url) return;
    if (Platform.OS === 'web') { try { await navigator.clipboard.writeText(url); window.alert('Referral link copied'); } catch {} }
    else Share.share({ message: `Join HijaMarket with my referral link: ${url}` });
  }

  return (
    <ScrollView contentContainerStyle={st.scroll}
      refreshControl={<RefreshControl refreshing={ib.refreshing} onRefresh={() => { ib.refetch(); net.refetch(); }} tintColor={colors.green} />}>
      {pending ? (
        <View style={st.pendingBanner}>
          <Feather name="clock" size={16} color={colors.orange} />
          <Text style={st.pendingTxt}>Your IB application is pending review. Some figures may not be active yet.</Text>
        </View>
      ) : null}

      <View style={st.hero}>
        <Text style={st.heroLabel}>Commission balance</Text>
        <Text style={st.heroValue}>{money(t.comm_balance)}</Text>
        <Text style={st.heroMeta}>Earned {money(t.total_commission)} · Withdrawn {money(t.withdrawn_commission)}</Text>
        <TouchableOpacity activeOpacity={0.85} style={st.wdBtn} onPress={() => setWd(true)}>
          <Feather name="arrow-up-circle" size={16} color="#fff" />
          <Text style={{ color: '#fff', fontWeight: '700' }}>Withdraw Commission</Text>
        </TouchableOpacity>
      </View>

      <IbWithdrawModal visible={wd} balance={Number(t.comm_balance || 0)} onClose={() => setWd(false)}
        onDone={() => { setWd(false); invalidate('/client/ib'); ib.refetch(); }} />

      <View style={st.grid}>
        <View style={st.row}>
          <StatCard icon="users" label="Referred Clients" value={String(t.clients ?? 0)} sub="Network" accent={colors.green} />
          <StatCard icon="git-branch" label="Sub-IBs" value={String(t.sub_ibs ?? 0)} sub="Partners" />
        </View>
        <View style={st.row}>
          <StatCard icon="clock" label="Pending" value={money(t.pending_commission)} sub="Commission" accent={colors.orange} />
          <StatCard icon="activity" label="Total Lots" value={(t.total_lots ?? 0).toFixed(2)} sub="Volume" />
        </View>
      </View>

      <Text style={st.section}>Partner Tools</Text>
      <View style={st.tools}>
        {TOOLS.map((tool) => (
          <TouchableOpacity key={tool.route} activeOpacity={0.85} style={st.tool}
            onPress={() => navigation?.navigate(tool.route)}>
            <View style={st.toolIcon}><Feather name={tool.icon} size={20} color={colors.accent} /></View>
            <Text style={st.toolLabel}>{tool.label}</Text>
          </TouchableOpacity>
        ))}
      </View>

      <Text style={st.section}>Referral link</Text>
      <TouchableOpacity activeOpacity={0.85} onPress={shareLink} style={st.linkCard}>
        <View style={[st.linkIcon, { backgroundColor: colors.green }]}><Feather name="link" size={20} color="#fff" /></View>
        <View style={{ flex: 1, marginLeft: 12 }}>
          <Text style={st.linkCode}>{ib.data.referral_code}</Text>
          <Text style={st.linkUrl} numberOfLines={1}>{ib.data.referral_url}</Text>
        </View>
        <View style={st.shareBtn}><Text style={st.shareTxt}>Share</Text></View>
      </TouchableOpacity>

      <Text style={st.section}>My Network ({clients.length})</Text>
      {clients.length === 0 ? <Empty icon="👥" text="No referred clients yet" /> : clients.slice(0, 30).map((c) => (
        <View key={c.id} style={st.netRow}>
          <View style={{ flex: 1 }}>
            <Text style={st.netName}>{c.name?.trim() || c.email}</Text>
            <Text style={st.netSub}>{c.email}{c.country ? ' · ' + c.country : ''}</Text>
          </View>
          <View style={{ alignItems: 'flex-end' }}>
            <View style={[st.badge, { backgroundColor: statusColor(c.status) + '1f' }]}>
              <Text style={[st.badgeTxt, { color: statusColor(c.status) }]}>{c.status}</Text>
            </View>
            <Text style={st.netDep}>{money(c.total_deposits_amount)}</Text>
          </View>
        </View>
      ))}

      {subs.length > 0 && (
        <>
          <Text style={st.section}>Sub-IBs ({subs.length})</Text>
          {subs.map((s) => (
            <View key={s.id} style={st.netRow}>
              <View style={{ flex: 1 }}>
                <Text style={st.netName}>{s.name || s.email}</Text>
                <Text style={st.netSub}>Code: {s.referral_code}</Text>
              </View>
              <Text style={st.netDep}>{money(s.total_commission)}</Text>
            </View>
          ))}
        </>
      )}
    </ScrollView>
  );
}

function IbWithdrawModal({ visible, balance, onClose, onDone }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const [amount, setAmount] = useState('');
  const [bank, setBank] = useState(''); const [acct, setAcct] = useState('');
  const [busy, setBusy] = useState(false); const [error, setError] = useState('');
  async function submit() {
    setError(''); const amt = parseFloat(amount);
    if (!amt || amt <= 0) { setError('Enter a valid amount'); return; }
    if (amt > balance) { setError('Amount exceeds your commission balance'); return; }
    setBusy(true);
    try {
      await api.post('/client/ib/withdraw', { amount: amt, method: 'bank', bank_name: bank, account_number: acct }, { idempotencyKey: uuid() });
      const m = 'Withdrawal request submitted.';
      Platform.OS === 'web' ? window.alert(m) : Alert.alert('Submitted', m);
      onDone();
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  }
  return (
    <Modal visible={visible} transparent animationType="slide" onRequestClose={onClose}>
      <View style={st.backdrop} />
      <View style={st.sheet}>
        <Text style={st.sheetTitle}>Withdraw Commission</Text>
        <Text style={st.netSub}>Available: {money(balance)}</Text>
        <Field label="Amount (USD)" keyboardType="decimal-pad" value={amount} onChangeText={setAmount} />
        <Field label="Bank name" value={bank} onChangeText={setBank} />
        <Field label="Account number" value={acct} onChangeText={setAcct} />
        {error ? <Text style={{ color: colors.red, marginBottom: 8 }}>{error}</Text> : null}
        <Button title="Submit Request" loading={busy} onPress={submit} style={{ backgroundColor: colors.green }} />
        <Button title="Cancel" variant="ghost" onPress={onClose} />
      </View>
    </Modal>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  scroll: { padding: space.lg, paddingBottom: 40 },
  hero: { backgroundColor: colors.greenDim, borderRadius: radius.md, borderWidth: 1, borderColor: colors.green + '40', padding: space.lg },
  heroTitle: { color: colors.fg, fontSize: 18, fontWeight: '800', marginTop: 10 },
  heroSub: { color: colors.fg2, fontSize: 13, marginTop: 6, lineHeight: 19 },
  pendingBanner: { flexDirection: 'row', alignItems: 'center', gap: 8, backgroundColor: colors.orange + '1f',
    borderWidth: 1, borderColor: colors.orange + '40', borderRadius: radius.md, padding: space.md, marginBottom: space.md },
  pendingTxt: { color: colors.fg, fontSize: 12.5, flex: 1, lineHeight: 17 },
  wdBtn: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, backgroundColor: colors.green, borderRadius: radius.md, paddingVertical: 12, marginTop: space.md },
  tools: { flexDirection: 'row', flexWrap: 'wrap', marginHorizontal: -6 },
  tool: { width: '25%', alignItems: 'center', paddingVertical: 10 },
  toolIcon: { width: 52, height: 52, borderRadius: 16, backgroundColor: colors.accentDim, alignItems: 'center', justifyContent: 'center', marginBottom: 6 },
  toolLabel: { color: colors.fg2, fontSize: 11, fontWeight: '600', textAlign: 'center' },
  backdrop: { ...StyleSheet.absoluteFillObject, backgroundColor: 'rgba(2,4,10,0.6)' },
  sheet: { position: 'absolute', left: 0, right: 0, bottom: 0, backgroundColor: colors.bg2, borderTopLeftRadius: 22, borderTopRightRadius: 22, padding: space.xl },
  sheetTitle: { color: colors.fg, fontSize: 20, fontWeight: '800', marginBottom: 4 },
  heroLabel: { color: colors.fg2, fontSize: 13, fontWeight: '600' },
  heroValue: { color: colors.fg, fontSize: 32, fontWeight: '900', marginTop: 4 },
  heroMeta: { color: colors.fg2, fontSize: 13, marginTop: 6 },
  grid: { marginHorizontal: -space.xs, marginTop: space.sm },
  row: { flexDirection: 'row' },
  section: { color: colors.fg, fontSize: 17, fontWeight: '800', marginTop: space.xl, marginBottom: space.sm },
  linkCard: { flexDirection: 'row', alignItems: 'center', backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.md },
  linkIcon: { width: 44, height: 44, borderRadius: 12, alignItems: 'center', justifyContent: 'center' },
  linkCode: { color: colors.green, fontWeight: '800', fontSize: 15 },
  linkUrl: { color: colors.fg2, fontSize: 12, marginTop: 2 },
  shareBtn: { backgroundColor: colors.cardSolid, borderWidth: 1, borderColor: colors.green, borderRadius: radius.pill, paddingHorizontal: 16, paddingVertical: 8 },
  shareTxt: { color: colors.green, fontWeight: '700' },
  netRow: { flexDirection: 'row', alignItems: 'center', backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.md, marginBottom: space.sm },
  netName: { color: colors.fg, fontWeight: '700', fontSize: 14 },
  netSub: { color: colors.fg2, fontSize: 12, marginTop: 2 },
  netDep: { color: colors.green, fontWeight: '800', fontSize: 13, marginTop: 4 },
  badge: { paddingHorizontal: 10, paddingVertical: 3, borderRadius: radius.pill },
  badgeTxt: { fontSize: 11, fontWeight: '700', textTransform: 'capitalize' },
});
