import React, { useState, useMemo } from 'react';
import { View, Text, ScrollView, TouchableOpacity, StyleSheet, Modal, Platform, Alert, Linking } from 'react-native';
import { Feather } from '@expo/vector-icons';
import { LinearGradient } from 'expo-linear-gradient';
import { Card, Title, Subtle, Field, Button } from '../../components/ui';
import { SafeAreaView } from 'react-native-safe-area-context';
import { api } from '../../api';
import { gradients, radius, space, money } from '../../theme';
import { useTheme } from '../../ThemeContext';

/** Account detail + per-account actions (history, performance, MT5 password, leverage, swap-free). */
export default function AccountDetailScreen({ route, navigation }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const a = route.params?.account || {};
  const login = a.login;
  const [sheet, setSheet] = useState(null); // password | leverage | islamic

  const done = (m) => { setSheet(null); Platform.OS === 'web' ? window.alert(m) : Alert.alert('Done', m); };

  return (
    <SafeAreaView style={{ flex: 1, backgroundColor: colors.bg }} edges={['left', 'right']}>
      <ScrollView contentContainerStyle={{ padding: space.lg }}>
        <LinearGradient colors={gradients.primary} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }}
          style={{ borderRadius: radius.lg, padding: space.lg, shadowColor: colors.primary, shadowOpacity: 0.18, shadowRadius: 12, shadowOffset: { width: 0, height: 4 }, elevation: 3 }}>
          <Text style={{ color: 'rgba(4,20,15,0.65)', fontSize: 13, fontWeight: '700' }}>{a.label} · #{login}</Text>
          <Text style={{ color: '#04140F', fontSize: 30, fontWeight: '900', marginTop: 4 }}>{money(a.balance, a.currency)}</Text>
          <View style={{ flexDirection: 'row', gap: 18, marginTop: 8 }}>
            <Text style={{ color: 'rgba(4,20,15,0.7)', fontSize: 13, fontWeight: '600' }}>Equity {money(a.equity, a.currency)}</Text>
            <Text style={{ color: 'rgba(4,20,15,0.7)', fontSize: 13, fontWeight: '600' }}>Free {money(a.marginFree, a.currency)}</Text>
          </View>
        </LinearGradient>

        <Text style={st.section}>Trade</Text>
        <Nav icon="plus-circle" label="New Order" onPress={() => navigation.navigate('TradeTerminal', { login })} />
        <Nav icon="layers" label="Open Positions & Orders" onPress={() => navigation.navigate('Positions', { login })} />
        <Nav icon="external-link" label="Open in MetaTrader 5" onPress={() => openInMT5()} />

        <Text style={st.section}>Insights</Text>
        <Nav icon="clock" label="Trading History" onPress={() => navigation.navigate('TradingHistory', { login })} />
        <Nav icon="trending-up" label="Performance & Stats" onPress={() => navigation.navigate('Performance', { login })} />
        <Nav icon="file-text" label="Account Statement" onPress={() => navigation.navigate('Statement', { login })} />

        <Text style={st.section}>Account Actions</Text>
        {(a.is_demo || a.account_type === 'demo') ? (
          <Nav icon="refresh-cw" label="Reset Demo Balance" onPress={async () => {
            try { const r = await api.post(`/client/accounts/${login}/demo-reset`, {}); done(r?.message || 'Demo balance reset.'); }
            catch (e) { done(e.message || 'Could not reset'); }
          }} />
        ) : null}
        <Nav icon="lock" label="Change Trading Password" onPress={() => setSheet('password')} />
        <Nav icon="sliders" label="Request Leverage Change" onPress={() => setSheet('leverage')} />
        <Nav icon="moon" label="Request Swap-free (Islamic)" onPress={() => setSheet('islamic')} last />
      </ScrollView>

      <PasswordSheet visible={sheet === 'password'} login={login} onClose={() => setSheet(null)} onDone={() => done('Trading password updated.')} />
      <LeverageSheet visible={sheet === 'leverage'} login={login} onClose={() => setSheet(null)} onDone={() => done('Leverage change requested.')} />
      <IslamicSheet visible={sheet === 'islamic'} login={login} onClose={() => setSheet(null)} onDone={() => done('Swap-free request submitted.')} />
    </SafeAreaView>
  );
}

/** Deep-link to the MetaTrader 5 mobile app; fall back to the app store. */
async function openInMT5() {
  const store = Platform.OS === 'ios'
    ? 'https://apps.apple.com/app/metatrader-5/id413251709'
    : 'https://play.google.com/store/apps/details?id=net.metaquotes.metatrader5';
  try {
    const can = await Linking.canOpenURL('metatrader5://');
    if (can) { await Linking.openURL('metatrader5://'); return; }
  } catch {}
  Linking.openURL(store);
}

function Nav({ icon, label, onPress, last }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  return (
    <TouchableOpacity onPress={onPress} activeOpacity={0.7}
      style={[st.nav, !last && { borderBottomWidth: 1, borderBottomColor: colors.border }]}>
      <Feather name={icon} size={20} color={colors.fg} style={{ width: 30 }} />
      <Text style={{ color: colors.fg, fontSize: 15, fontWeight: '600', flex: 1 }}>{label}</Text>
      <Feather name="chevron-right" size={18} color={colors.fg3} />
    </TouchableOpacity>
  );
}

function Sheet({ visible, title, onClose, children }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  return (
    <Modal visible={visible} transparent animationType="slide" onRequestClose={onClose}>
      <View style={st.backdrop} />
      <View style={st.sheet}>
        <Title style={{ marginBottom: space.md }}>{title}</Title>
        {children}
        <Button title="Cancel" variant="ghost" onPress={onClose} />
      </View>
    </Modal>
  );
}

function PasswordSheet({ visible, login, onClose, onDone }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const [type, setType] = useState('master');
  const [pw, setPw] = useState(''); const [confirm, setConfirm] = useState('');
  const [busy, setBusy] = useState(false); const [error, setError] = useState('');
  async function submit() {
    setError('');
    if (pw.length < 8) { setError('New password must be at least 8 characters'); return; }
    setBusy(true);
    try {
      await api.post(`/client/accounts/${login}/password`, { type, new_password: pw, confirm_password: confirm });
      setPw(''); setConfirm(''); onDone();
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  }
  return (
    <Sheet visible={visible} title="Change Trading Password" onClose={onClose}>
      <View style={{ flexDirection: 'row', gap: 8, marginBottom: space.md }}>
        {[['master', 'Master'], ['investor', 'Investor']].map(([k, l]) => (
          <TouchableOpacity key={k} onPress={() => setType(k)} style={[st.pill, { borderColor: type === k ? colors.primary : colors.border, backgroundColor: type === k ? colors.primaryDim : colors.cardSolid }]}>
            <Text style={{ color: type === k ? colors.fg : colors.fg2, fontWeight: '700' }}>{l}</Text>
          </TouchableOpacity>
        ))}
      </View>
      <Field label="New trading password" secureTextEntry value={pw} onChangeText={setPw} />
      <Field label="Confirm your account password" secureTextEntry value={confirm} onChangeText={setConfirm} />
      {error ? <Text style={st.err}>{error}</Text> : null}
      <Button title="Update Password" loading={busy} onPress={submit} />
    </Sheet>
  );
}

function LeverageSheet({ visible, login, onClose, onDone }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const [lev, setLev] = useState('500'); const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false); const [error, setError] = useState('');
  async function submit() {
    setError(''); const n = parseInt(lev, 10);
    if (!n || n < 1 || n > 3000) { setError('Enter a leverage between 1 and 3000'); return; }
    setBusy(true);
    try { await api.post(`/client/accounts/${login}/leverage`, { requested_leverage: n, reason }); onDone(); }
    catch (e) { setError(e.message); } finally { setBusy(false); }
  }
  return (
    <Sheet visible={visible} title="Request Leverage Change" onClose={onClose}>
      <Field label="Requested leverage (1:N)" keyboardType="number-pad" value={lev} onChangeText={setLev} />
      <Field label="Reason (optional)" value={reason} onChangeText={setReason} />
      {error ? <Text style={st.err}>{error}</Text> : null}
      <Button title="Submit Request" loading={busy} onPress={submit} />
    </Sheet>
  );
}

function IslamicSheet({ visible, login, onClose, onDone }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const [reason, setReason] = useState('');
  const [busy, setBusy] = useState(false); const [error, setError] = useState('');
  async function submit() {
    setBusy(true); setError('');
    try { await api.post(`/client/accounts/${login}/islamic`, { reason }); onDone(); }
    catch (e) { setError(e.message); } finally { setBusy(false); }
  }
  return (
    <Sheet visible={visible} title="Swap-free (Islamic) Account" onClose={onClose}>
      <Subtle style={{ marginBottom: space.md }}>Request to convert this account to swap-free, in line with Islamic finance.</Subtle>
      <Field label="Reason (optional)" value={reason} onChangeText={setReason} />
      {error ? <Text style={st.err}>{error}</Text> : null}
      <Button title="Submit Request" loading={busy} onPress={submit} />
    </Sheet>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  section: { color: colors.fg, fontSize: 16, fontWeight: '800', marginTop: space.xl, marginBottom: space.xs },
  nav: { flexDirection: 'row', alignItems: 'center', paddingVertical: 16, backgroundColor: colors.cardSolid, paddingHorizontal: space.md, marginHorizontal: -space.md },
  backdrop: { ...StyleSheet.absoluteFillObject, backgroundColor: 'rgba(2,4,10,0.6)' },
  sheet: { position: 'absolute', left: 0, right: 0, bottom: 0, backgroundColor: colors.bg2, borderTopLeftRadius: 22, borderTopRightRadius: 22, padding: space.xl },
  pill: { flex: 1, alignItems: 'center', paddingVertical: 12, borderRadius: radius.md, borderWidth: 1 },
  err: { color: colors.red, marginBottom: 8 },
});
