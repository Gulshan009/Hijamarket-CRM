import React, { useState, useMemo } from 'react';
import { View, Text, ScrollView, TouchableOpacity, StyleSheet, Modal, Linking, Platform, Alert, ActivityIndicator } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Feather } from '@expo/vector-icons';
import { Field, Button, Loader } from '../../components/ui';
import { api, uuid } from '../../api';
import { useFetch } from '../../hooks';
import { radius, space, money } from '../../theme';
import { useTheme } from '../../ThemeContext';

/** Lazy clipboard copy — uses expo-clipboard if present, else web clipboard, else no-op. */
async function copyToClipboard(text) {
  try {
    if (Platform.OS === 'web') { await navigator.clipboard?.writeText(text); return true; }
    const Clipboard = require('expo-clipboard');
    await Clipboard.setStringAsync(text);
    return true;
  } catch { return false; }
}

/** Funding hub: choose how to deposit — card/online, crypto, or manual transfer. */
export default function FundingScreen({ navigation }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const { data: methods, loading } = useFetch('/client/payment-methods');
  const { data: accounts } = useFetch('/client/accounts');
  const [login, setLogin] = useState(null);
  const [sheet, setSheet] = useState(null); // 'crypto' | 'online'

  React.useEffect(() => { if (!login && accounts?.length) setLogin((accounts.find((a) => a.status === 'active') || accounts[0]).login); }, [accounts, login]);
  if (loading) return <Loader text="Loading funding options…" />;

  const acct = (accounts || []).find((a) => a.login === login);

  return (
    <SafeAreaView style={st.screen} edges={['left', 'right']}>
      <ScrollView contentContainerStyle={{ padding: space.lg, paddingBottom: 40 }}>
        <Text style={st.cap}>Deposit to account</Text>
        <View style={st.acctRow}>
          {(accounts || []).slice(0, 4).map((a) => {
            const on = a.login === login;
            return (
              <TouchableOpacity key={a.login} onPress={() => setLogin(a.login)} activeOpacity={0.85}
                style={[st.acctChip, on ? st.acctOn : st.acctOff]}>
                <Text style={[st.acctTxt, { color: on ? '#04140F' : colors.fg }]}>#{a.login}</Text>
              </TouchableOpacity>
            );
          })}
        </View>
        {acct ? <Text style={st.bal}>Balance {money(acct.balance, acct.currency)}</Text> : null}

        <Text style={st.section}>Choose a method</Text>
        {methods?.online?.enabled ? (
          <Method icon="credit-card" title="Card / Online" sub={`Instant via ${methods.online.provider || 'secure checkout'}`} onPress={() => setSheet('online')} />
        ) : (
          <Method icon="credit-card" title="Card / Online" sub="Currently unavailable — use bank or crypto" disabled />
        )}
        {(methods?.crypto || []).length > 0 ? (
          <Method icon="hash" title="Cryptocurrency" sub={methods.crypto.map((c) => c.network).join(', ')} onPress={() => setSheet('crypto')} />
        ) : null}
        <Method icon="home" title="Bank Transfer" sub="Manual — upload your receipt" onPress={() => navigation.navigate('Deposit')} />
      </ScrollView>

      <OnlineSheet visible={sheet === 'online'} login={login} onClose={() => setSheet(null)} />
      <CryptoSheet visible={sheet === 'crypto'} login={login} networks={methods?.crypto || []} onClose={() => setSheet(null)} />
    </SafeAreaView>
  );
}

function Method({ icon, title, sub, onPress, disabled }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  return (
    <TouchableOpacity disabled={disabled} onPress={onPress} activeOpacity={0.85} style={[st.method, disabled && { opacity: 0.55 }]}>
      <View style={st.mIcon}><Feather name={icon} size={20} color={colors.accent} /></View>
      <View style={{ flex: 1, marginLeft: 12 }}>
        <Text style={st.mTitle}>{title}</Text>
        <Text style={st.mSub}>{sub}</Text>
      </View>
      {!disabled ? <Feather name="chevron-right" size={18} color={colors.fg3} /> : null}
    </TouchableOpacity>
  );
}

function OnlineSheet({ visible, login, onClose }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const [amount, setAmount] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  async function submit() {
    setError('');
    if (!(parseFloat(amount) > 0)) { setError('Enter an amount'); return; }
    setBusy(true);
    try {
      const res = await api.post('/client/deposits/online', { mt5_login: login, amount: parseFloat(amount) }, { idempotencyKey: uuid() });
      const url = res?.data?.redirect_url;
      if (url) { Linking.openURL(url); onClose(); }
      else { Platform.OS === 'web' ? window.alert(res?.message) : Alert.alert('Deposit', res?.message || 'Request created'); onClose(); }
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  }
  return (
    <Sheet visible={visible} title="Card / Online Deposit" onClose={onClose}>
      <Field label="Amount (USD)" keyboardType="decimal-pad" value={amount} onChangeText={setAmount} />
      {error ? <Text style={st.err}>{error}</Text> : null}
      <Button title="Continue to Payment" loading={busy} onPress={submit} />
      <Button title="Cancel" variant="ghost" onPress={onClose} />
    </Sheet>
  );
}

function CryptoSheet({ visible, login, networks, onClose }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const [network, setNetwork] = useState(null);
  const [amount, setAmount] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [result, setResult] = useState(null);

  React.useEffect(() => { if (visible && networks.length && !network) setNetwork(networks[0].network); }, [visible, networks, network]);

  async function submit() {
    setError('');
    if (!(parseFloat(amount) > 0)) { setError('Enter an amount'); return; }
    setBusy(true);
    try {
      const res = await api.post('/client/deposits/crypto', { mt5_login: login, amount: parseFloat(amount), network }, { idempotencyKey: uuid() });
      setResult(res?.data);
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  }
  const close = () => { setResult(null); setAmount(''); onClose(); };

  return (
    <Sheet visible={visible} title="Crypto Deposit" onClose={close}>
      {result ? (
        <View>
          <Text style={st.note}>Send exactly <Text style={{ fontWeight: '800', color: colors.fg }}>{result.amount} USD</Text> worth of {result.network} to:</Text>
          <View style={st.addrBox}>
            <Text style={st.addr} numberOfLines={2}>{result.address}</Text>
            <TouchableOpacity onPress={() => copyToClipboard(result.address)} style={st.copy}>
              <Feather name="copy" size={18} color={colors.accent} />
            </TouchableOpacity>
          </View>
          <Text style={st.ref}>Reference: {result.reference}</Text>
          <Text style={st.hint}>Your deposit is marked pending until our team confirms the transaction on-chain.</Text>
          <Button title="Done" onPress={close} />
        </View>
      ) : (
        <View>
          <Text style={st.cap}>Network</Text>
          <View style={st.netRow}>
            {networks.map((n) => {
              const on = n.network === network;
              return (
                <TouchableOpacity key={n.network} onPress={() => setNetwork(n.network)} activeOpacity={0.85}
                  style={[st.net, on ? st.netOn : st.netOff]}>
                  <Text style={[st.netTxt, { color: on ? '#04140F' : colors.fg }]}>{n.network}</Text>
                </TouchableOpacity>
              );
            })}
          </View>
          <Field label="Amount (USD)" keyboardType="decimal-pad" value={amount} onChangeText={setAmount} />
          {error ? <Text style={st.err}>{error}</Text> : null}
          <Button title="Get Deposit Address" loading={busy} onPress={submit} />
          <Button title="Cancel" variant="ghost" onPress={close} />
        </View>
      )}
    </Sheet>
  );
}

function Sheet({ visible, title, onClose, children }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  return (
    <Modal visible={visible} transparent animationType="slide" onRequestClose={onClose}>
      <View style={st.backdrop} />
      <View style={st.sheet}>
        <Text style={st.sheetTitle}>{title}</Text>
        {children}
      </View>
    </Modal>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.bg },
  cap: { color: colors.fg2, fontSize: 12, fontWeight: '700', textTransform: 'uppercase', letterSpacing: 0.6, marginBottom: space.sm },
  acctRow: { flexDirection: 'row', gap: 8, flexWrap: 'wrap' },
  acctChip: { paddingHorizontal: 14, paddingVertical: 9, borderRadius: radius.pill, borderWidth: 1 },
  acctOn: { backgroundColor: colors.primary, borderColor: colors.primary },
  acctOff: { backgroundColor: colors.cardSolid, borderColor: colors.border },
  acctTxt: { fontWeight: '700', fontSize: 13 },
  bal: { color: colors.fg2, fontSize: 12, marginTop: 8 },
  section: { color: colors.fg, fontSize: 16, fontWeight: '800', marginTop: space.xl, marginBottom: space.sm },
  method: { flexDirection: 'row', alignItems: 'center', backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.lg, marginBottom: space.md },
  mIcon: { width: 44, height: 44, borderRadius: 10, backgroundColor: colors.accentDim, alignItems: 'center', justifyContent: 'center' },
  mTitle: { color: colors.fg, fontWeight: '800', fontSize: 15 },
  mSub: { color: colors.fg2, fontSize: 12, marginTop: 3 },
  backdrop: { ...StyleSheet.absoluteFillObject, backgroundColor: 'rgba(2,4,10,0.6)' },
  sheet: { position: 'absolute', left: 0, right: 0, bottom: 0, backgroundColor: colors.bg2, borderTopLeftRadius: 22, borderTopRightRadius: 22, padding: space.xl },
  sheetTitle: { color: colors.fg, fontSize: 18, fontWeight: '800', marginBottom: space.md },
  err: { color: colors.red, fontSize: 13, marginBottom: 8, fontWeight: '600' },
  note: { color: colors.fg2, fontSize: 14, marginBottom: space.md, lineHeight: 20 },
  addrBox: { flexDirection: 'row', alignItems: 'center', backgroundColor: colors.cardAlt, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.md },
  addr: { color: colors.fg, fontSize: 13, flex: 1, fontFamily: Platform.OS === 'ios' ? 'Menlo' : 'monospace' },
  copy: { padding: 8 },
  ref: { color: colors.fg2, fontSize: 12, marginTop: 10 },
  hint: { color: colors.fg3, fontSize: 11, marginTop: 8, marginBottom: space.md, lineHeight: 15 },
  netRow: { flexDirection: 'row', gap: 8, flexWrap: 'wrap', marginBottom: space.md },
  net: { paddingHorizontal: 14, paddingVertical: 9, borderRadius: radius.md, borderWidth: 1 },
  netOn: { backgroundColor: colors.primary, borderColor: colors.primary },
  netOff: { backgroundColor: colors.cardSolid, borderColor: colors.border },
  netTxt: { fontWeight: '700', fontSize: 13 },
});
