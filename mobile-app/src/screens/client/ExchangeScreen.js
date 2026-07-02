import React, { useState, useEffect, useMemo } from 'react';
import { View, Text, ScrollView, TouchableOpacity, StyleSheet } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Feather } from '@expo/vector-icons';
import { Field, Button, Loader } from '../../components/ui';
import { api, uuid } from '../../api';
import { useFetch, invalidate } from '../../hooks';
import { radius, space, money } from '../../theme';
import { useTheme } from '../../ThemeContext';

/** Currency exchange between the client's own trading accounts. */
export default function ExchangeScreen({ navigation }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const { data: accounts, loading } = useFetch('/client/accounts');
  const [from, setFrom] = useState(null);
  const [to, setTo] = useState(null);
  const [amount, setAmount] = useState('');
  const [quote, setQuote] = useState(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [done, setDone] = useState(null);

  useEffect(() => {
    if (accounts?.length >= 1 && !from) setFrom(accounts[0].login);
    if (accounts?.length >= 2 && !to) setTo(accounts[1].login);
  }, [accounts, from, to]);

  const fa = (accounts || []).find((a) => a.login === from);
  const ta = (accounts || []).find((a) => a.login === to);

  // Fetch an indicative quote when inputs change.
  useEffect(() => {
    if (!fa || !ta || !(parseFloat(amount) > 0)) { setQuote(null); return; }
    let alive = true;
    api.get('/client/exchange/quote', { from: fa.currency || 'USD', to: ta.currency || 'USD', amount: parseFloat(amount) })
      .then((q) => { if (alive) setQuote(q); }).catch(() => {});
    return () => { alive = false; };
  }, [fa, ta, amount]);

  if (loading) return <Loader text="Loading accounts…" />;

  async function submit() {
    setError('');
    if (!from || !to || from === to) { setError('Choose two different accounts'); return; }
    if (!(parseFloat(amount) > 0)) { setError('Enter an amount'); return; }
    setBusy(true);
    try {
      const res = await api.post('/client/exchange', { from_login: from, to_login: to, amount: parseFloat(amount) }, { idempotencyKey: uuid() });
      invalidate('/client/'); setDone(res?.data || {});
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  }

  if (done) {
    return (
      <SafeAreaView style={st.screen} edges={['left', 'right']}>
        <View style={st.doneWrap}>
          <View style={st.okIcon}><Feather name="check" size={32} color="#fff" /></View>
          <Text style={st.doneTitle}>Exchange Requested</Text>
          <Text style={st.doneSub}>{money(parseFloat(amount), fa?.currency)} → {money(done.converted, ta?.currency)} at {done.rate}. It will be processed shortly.</Text>
          <Button title="Done" onPress={() => navigation.goBack()} style={{ marginTop: 24, alignSelf: 'stretch' }} />
        </View>
      </SafeAreaView>
    );
  }

  return (
    <SafeAreaView style={st.screen} edges={['left', 'right']}>
      <ScrollView contentContainerStyle={{ padding: space.lg, paddingBottom: 40 }} keyboardShouldPersistTaps="handled">
        <Picker label="From account" accounts={accounts} value={from} onChange={setFrom} />
        <View style={st.swap}><Feather name="arrow-down" size={18} color={colors.fg2} /></View>
        <Picker label="To account" accounts={accounts} value={to} onChange={setTo} />

        <Field label={`Amount (${fa?.currency || 'USD'})`} keyboardType="decimal-pad" value={amount} onChangeText={setAmount} />

        {quote ? (
          <View style={st.quote}>
            <Text style={st.qLine}>Rate <Text style={st.qVal}>1 {quote.from} = {quote.rate} {quote.to}</Text></Text>
            <Text style={st.qLine}>You receive <Text style={[st.qVal, { color: colors.green }]}>{money(quote.converted, ta?.currency)}</Text></Text>
          </View>
        ) : null}

        {error ? <Text style={st.err}>{error}</Text> : null}
        <Button title="Request Exchange" onPress={submit} loading={busy} />
        <Text style={st.disclaimer}>Rates are indicative; the final converted amount is confirmed when the exchange is processed.</Text>
      </ScrollView>
    </SafeAreaView>
  );
}

function Picker({ label, accounts, value, onChange }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  return (
    <View style={{ marginBottom: space.md }}>
      <Text style={st.cap}>{label}</Text>
      <View style={st.row}>
        {(accounts || []).map((a) => {
          const on = a.login === value;
          return (
            <TouchableOpacity key={a.login} onPress={() => onChange(a.login)} activeOpacity={0.85}
              style={[st.chip, on ? st.chipOn : st.chipOff]}>
              <Text style={[st.chipTxt, { color: on ? '#04140F' : colors.fg }]}>#{a.login}</Text>
              <Text style={[st.chipCur, { color: on ? '#dbe5fb' : colors.fg2 }]}>{a.currency || 'USD'}</Text>
            </TouchableOpacity>
          );
        })}
      </View>
    </View>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.bg },
  cap: { color: colors.fg2, fontSize: 12, fontWeight: '700', textTransform: 'uppercase', letterSpacing: 0.6, marginBottom: space.sm },
  row: { flexDirection: 'row', gap: 8, flexWrap: 'wrap' },
  chip: { paddingHorizontal: 14, paddingVertical: 9, borderRadius: radius.md, borderWidth: 1, alignItems: 'center' },
  chipOn: { backgroundColor: colors.primary, borderColor: colors.primary },
  chipOff: { backgroundColor: colors.cardSolid, borderColor: colors.border },
  chipTxt: { fontWeight: '700', fontSize: 13 },
  chipCur: { fontSize: 10, marginTop: 1 },
  swap: { alignItems: 'center', marginVertical: 2 },
  quote: { backgroundColor: colors.cardAlt, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.lg, marginBottom: space.md },
  qLine: { color: colors.fg2, fontSize: 13, marginVertical: 3 },
  qVal: { color: colors.fg, fontWeight: '800' },
  err: { color: colors.red, fontSize: 13, marginBottom: space.sm, fontWeight: '600' },
  disclaimer: { color: colors.fg3, fontSize: 11, marginTop: space.md, lineHeight: 16 },
  doneWrap: { flex: 1, alignItems: 'center', justifyContent: 'center', padding: space.xl },
  okIcon: { width: 72, height: 72, borderRadius: 36, backgroundColor: colors.green, alignItems: 'center', justifyContent: 'center' },
  doneTitle: { color: colors.fg, fontSize: 22, fontWeight: '900', marginTop: 16 },
  doneSub: { color: colors.fg2, fontSize: 14, textAlign: 'center', marginTop: 8, lineHeight: 20 },
});
