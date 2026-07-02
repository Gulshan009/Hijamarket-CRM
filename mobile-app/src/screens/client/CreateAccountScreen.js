import React, { useState, useEffect, useMemo } from 'react';
import { View, Text, ScrollView, TouchableOpacity, StyleSheet } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Feather } from '@expo/vector-icons';
import { Field, Button, Loader } from '../../components/ui';
import { api, uuid } from '../../api';
import { useFetch, invalidate } from '../../hooks';
import { radius, space, money } from '../../theme';
import { useTheme } from '../../ThemeContext';

/** Open a new live or demo MT5 account from the configured account groups. */
export default function CreateAccountScreen({ navigation }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const { data: groups, loading } = useFetch('/client/account-groups');
  const [sel, setSel] = useState(null);
  const [leverage, setLeverage] = useState('100');
  const [label, setLabel] = useState('');
  const [master, setMaster] = useState('');
  const [investor, setInvestor] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [result, setResult] = useState(null);

  useEffect(() => {
    if (groups?.length && !sel) {
      const def = groups.find((g) => g.is_default) || groups[0];
      setSel(def.mt5_group);
      setLeverage(String(Math.min(100, def.leverage_max || 100)));
    }
  }, [groups, sel]);

  if (loading) return <Loader text="Loading account types…" />;
  const list = groups || [];
  const chosen = list.find((g) => g.mt5_group === sel);

  async function submit() {
    setError('');
    if (!chosen) { setError('Choose an account type'); return; }
    const rule = (p) => p.length >= 8 && /[A-Z]/.test(p) && /[a-z]/.test(p) && /[0-9]/.test(p);
    if (!rule(master)) { setError('Master password needs 8+ chars with upper, lower and a number'); return; }
    if (investor && !rule(investor)) { setError('Investor password needs 8+ chars with upper, lower and a number'); return; }
    setBusy(true);
    try {
      const res = await api.post('/client/accounts', {
        mt5_group: chosen.mt5_group,
        leverage: parseInt(leverage, 10) || 100,
        label, master_password: master, investor_password: investor,
      }, { idempotencyKey: uuid() });
      invalidate('/client/accounts');
      setResult(res?.data || {});
    } catch (e) { setError(e.message || 'Could not open the account'); } finally { setBusy(false); }
  }

  if (result) {
    return (
      <SafeAreaView style={st.screen} edges={['left', 'right']}>
        <View style={st.done}>
          <View style={st.okIcon}><Feather name="check" size={32} color="#fff" /></View>
          <Text style={st.doneTitle}>Account #{result.login} Created</Text>
          <Text style={st.doneSub}>Your {result.account_type} account is ready. Use your master password to log in to MT5.</Text>
          <Button title="Go to Accounts" onPress={() => navigation.goBack()} style={{ marginTop: 24, alignSelf: 'stretch' }} />
        </View>
      </SafeAreaView>
    );
  }

  return (
    <SafeAreaView style={st.screen} edges={['left', 'right']}>
      <ScrollView contentContainerStyle={{ padding: space.lg, paddingBottom: 40 }} keyboardShouldPersistTaps="handled">
        <Text style={st.cap}>Account type</Text>
        {list.map((g) => {
          const on = g.mt5_group === sel;
          return (
            <TouchableOpacity key={g.mt5_group} activeOpacity={0.85}
              onPress={() => { setSel(g.mt5_group); setLeverage(String(Math.min(parseInt(leverage, 10) || 100, g.leverage_max || 100))); }}
              style={[st.group, on && st.groupOn]}>
              <View style={[st.radio, on && st.radioOn]}>{on ? <View style={st.dot} /> : null}</View>
              <View style={{ flex: 1, marginLeft: 12 }}>
                <View style={{ flexDirection: 'row', alignItems: 'center', gap: 8 }}>
                  <Text style={st.groupLabel}>{g.label || g.name}</Text>
                  <View style={[st.tag, { backgroundColor: (g.account_type === 'demo' ? colors.orange : colors.green) + '1f' }]}>
                    <Text style={[st.tagTxt, { color: g.account_type === 'demo' ? colors.orange : colors.green }]}>{g.account_type}</Text>
                  </View>
                </View>
                <Text style={st.groupMeta}>Up to 1:{g.leverage_max} · min {money(g.min_deposit, g.currency)} · {g.currency}</Text>
              </View>
            </TouchableOpacity>
          );
        })}
        {list.length === 0 ? <Text style={st.muted}>No account types are available right now. Please contact support.</Text> : null}

        <Text style={st.cap}>Leverage (1:N)</Text>
        <View style={st.levRow}>
          {[50, 100, 200, 500].filter((l) => !chosen || l <= chosen.leverage_max).map((l) => (
            <TouchableOpacity key={l} onPress={() => setLeverage(String(l))} activeOpacity={0.85}
              style={[st.lev, String(l) === leverage ? st.levOn : st.levOff]}>
              <Text style={[st.levTxt, { color: String(l) === leverage ? '#04140F' : colors.fg }]}>1:{l}</Text>
            </TouchableOpacity>
          ))}
        </View>

        <View style={{ marginTop: space.md }}>
          <Field label="Account label (optional)" value={label} onChangeText={setLabel} placeholder="e.g. My main account" />
          <Field label="Master password" secureTextEntry value={master} onChangeText={setMaster} placeholder="Min 8, upper/lower/number" />
          <Field label="Investor password (optional)" secureTextEntry value={investor} onChangeText={setInvestor} placeholder="Auto-generated if blank" />
        </View>

        {error ? <Text style={st.error}>{error}</Text> : null}
        <Button title="Open Account" onPress={submit} loading={busy} />
        <Text style={st.disclaimer}>The master password logs in to MT5 with full trading rights; the investor password is read-only. Keep them safe.</Text>
      </ScrollView>
    </SafeAreaView>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.bg },
  cap: { color: colors.fg2, fontSize: 12, fontWeight: '700', textTransform: 'uppercase', letterSpacing: 0.6, marginTop: space.lg, marginBottom: space.sm },
  group: { flexDirection: 'row', alignItems: 'center', backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.lg, marginBottom: space.sm },
  groupOn: { borderColor: colors.primary, backgroundColor: colors.primaryDim },
  radio: { width: 22, height: 22, borderRadius: 11, borderWidth: 2, borderColor: colors.borderIn, alignItems: 'center', justifyContent: 'center' },
  radioOn: { borderColor: colors.primary },
  dot: { width: 10, height: 10, borderRadius: 5, backgroundColor: colors.primary },
  groupLabel: { color: colors.fg, fontWeight: '800', fontSize: 15 },
  groupMeta: { color: colors.fg2, fontSize: 12, marginTop: 3 },
  tag: { paddingHorizontal: 8, paddingVertical: 2, borderRadius: radius.pill },
  tagTxt: { fontSize: 10, fontWeight: '800', textTransform: 'uppercase' },
  levRow: { flexDirection: 'row', gap: 8 },
  lev: { flex: 1, alignItems: 'center', paddingVertical: 12, borderRadius: radius.md, borderWidth: 1 },
  levOn: { backgroundColor: colors.primary, borderColor: colors.primary },
  levOff: { backgroundColor: colors.cardSolid, borderColor: colors.border },
  levTxt: { fontWeight: '800', fontSize: 14 },
  error: { color: colors.red, fontSize: 13, marginBottom: space.sm, fontWeight: '600' },
  muted: { color: colors.fg2, fontSize: 13, marginBottom: space.md },
  disclaimer: { color: colors.fg3, fontSize: 11, lineHeight: 16, marginTop: space.md },
  done: { flex: 1, alignItems: 'center', justifyContent: 'center', padding: space.xl },
  okIcon: { width: 72, height: 72, borderRadius: 36, backgroundColor: colors.green, alignItems: 'center', justifyContent: 'center' },
  doneTitle: { color: colors.fg, fontSize: 22, fontWeight: '900', marginTop: 16 },
  doneSub: { color: colors.fg2, fontSize: 14, textAlign: 'center', marginTop: 8, lineHeight: 20 },
});
