import React, { useState, useMemo } from 'react';
import { View, Text, ScrollView, TouchableOpacity, StyleSheet } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Feather } from '@expo/vector-icons';
import { Field, Button, Loader, Badge } from '../../components/ui';
import { api } from '../../api';
import { useFetch, invalidate } from '../../hooks';
import { radius, space, money } from '../../theme';
import { useTheme } from '../../ThemeContext';

/** Apply to become a copy-trading strategy provider with one of your accounts. */
export default function BecomeProviderScreen({ navigation }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const { data: prov, loading, refetch } = useFetch('/client/copytrading/provider');
  const { data: accounts } = useFetch('/client/accounts');
  const [login, setLogin] = useState(null);
  const [name, setName] = useState('');
  const [desc, setDesc] = useState('');
  const [fee, setFee] = useState('20');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  if (loading) return <Loader text="Loading…" />;
  const app = prov?.application;

  async function submit() {
    setError('');
    if (!login) { setError('Select a trading account'); return; }
    if (!name.trim()) { setError('Enter a public display name'); return; }
    setBusy(true);
    try {
      await api.post('/client/copytrading/become-provider', {
        mt5_login: login, display_name: name.trim(), description: desc.trim(), fee_percent: parseFloat(fee) || 0,
      });
      invalidate('/client/copytrading/provider'); refetch();
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  }

  return (
    <SafeAreaView style={st.screen} edges={['left', 'right']}>
      <ScrollView contentContainerStyle={{ padding: space.lg, paddingBottom: 40 }} keyboardShouldPersistTaps="handled">
        <View style={st.hero}>
          <Feather name="users" size={26} color={colors.accent} />
          <Text style={st.heroTitle}>Become a Strategy Provider</Text>
          <Text style={st.heroSub}>Let other clients copy your trades and earn a performance fee on the profit you generate.</Text>
        </View>

        {app ? (
          <View style={st.statusCard}>
            <View style={{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' }}>
              <Text style={st.statusName}>{app.display_name}</Text>
              <Badge label={app.status} />
            </View>
            <Text style={st.statusMeta}>Account #{app.mt5_login}</Text>
            <Text style={st.statusNote}>
              {app.status === 'pending' ? 'Your application is under review. We will notify you once approved.'
                : app.status === 'approved' ? 'You are an approved strategy provider 🎉'
                : 'Your previous application was not approved. You can apply again below.'}
            </Text>
          </View>
        ) : null}

        {(!app || app.status === 'rejected') ? (
          <>
            <Text style={st.cap}>Trading account</Text>
            <View style={st.acctRow}>
              {(accounts || []).filter((a) => a.status === 'active').map((a) => {
                const on = a.login === login;
                return (
                  <TouchableOpacity key={a.login} onPress={() => setLogin(a.login)} activeOpacity={0.85}
                    style={[st.acct, on ? st.acctOn : st.acctOff]}>
                    <Text style={[st.acctTxt, { color: on ? '#04140F' : colors.fg }]}>#{a.login}</Text>
                    <Text style={[st.acctBal, { color: on ? '#dbe5fb' : colors.fg2 }]}>{money(a.balance, a.currency)}</Text>
                  </TouchableOpacity>
                );
              })}
            </View>

            <Field label="Public display name" value={name} onChangeText={setName} placeholder="e.g. SteadyGrowthFX" />
            <Field label="Strategy description" value={desc} onChangeText={setDesc} multiline placeholder="Describe your approach, risk, markets…" />
            <Field label="Performance fee (%)" keyboardType="decimal-pad" value={fee} onChangeText={setFee} />

            {error ? <Text style={st.error}>{error}</Text> : null}
            <Button title="Submit Application" loading={busy} onPress={submit} />
            <Text style={st.disclaimer}>Approval depends on your account's trading history and risk profile. Performance fees are charged on net new profit (high-water mark).</Text>
          </>
        ) : null}
      </ScrollView>
    </SafeAreaView>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.bg },
  hero: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.lg, marginBottom: space.lg },
  heroTitle: { color: colors.fg, fontSize: 18, fontWeight: '800', marginTop: 10 },
  heroSub: { color: colors.fg2, fontSize: 13, marginTop: 6, lineHeight: 19 },
  statusCard: { backgroundColor: colors.cardAlt, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.lg, marginBottom: space.lg },
  statusName: { color: colors.fg, fontSize: 16, fontWeight: '800' },
  statusMeta: { color: colors.fg2, fontSize: 12, marginTop: 4 },
  statusNote: { color: colors.fg2, fontSize: 13, marginTop: 10, lineHeight: 18 },
  cap: { color: colors.fg2, fontSize: 12, fontWeight: '700', textTransform: 'uppercase', letterSpacing: 0.6, marginBottom: space.sm },
  acctRow: { flexDirection: 'row', gap: 8, flexWrap: 'wrap', marginBottom: space.md },
  acct: { paddingHorizontal: 14, paddingVertical: 10, borderRadius: radius.md, borderWidth: 1, alignItems: 'center' },
  acctOn: { backgroundColor: colors.primary, borderColor: colors.primary },
  acctOff: { backgroundColor: colors.cardSolid, borderColor: colors.border },
  acctTxt: { fontWeight: '700', fontSize: 13 },
  acctBal: { fontSize: 11, marginTop: 2 },
  error: { color: colors.red, fontSize: 13, marginBottom: space.sm, fontWeight: '600' },
  disclaimer: { color: colors.fg3, fontSize: 11, marginTop: space.md, lineHeight: 16 },
});
