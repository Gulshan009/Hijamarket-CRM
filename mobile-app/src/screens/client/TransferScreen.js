import React, { useState } from 'react';
import { View, Text, TouchableOpacity, Alert, Platform } from 'react-native';
import { Screen, Card, Title, Subtle, Field, Button, Loader } from '../../components/ui';
import { useFetch } from '../../hooks';
import { api, uuid } from '../../api';
import { money, radius, space } from '../../theme';
import { useTheme } from '../../ThemeContext';

/** Internal transfer between two of the client's own MT5 accounts. */
export default function TransferScreen({ navigation }) {
  const { colors } = useTheme();
  const { data: accounts, loading } = useFetch('/client/accounts');
  const [from, setFrom] = useState(null);
  const [to, setTo] = useState(null);
  const [amount, setAmount] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  if (loading) return <Loader />;
  const list = accounts || [];

  async function submit() {
    setError('');
    const amt = parseFloat(amount);
    if (!from || !to) { setError('Choose both accounts'); return; }
    if (from === to) { setError('Choose two different accounts'); return; }
    if (!amt || amt <= 0) { setError('Enter a valid amount'); return; }
    setBusy(true);
    try {
      await api.post('/client/transfers', { from_login: from, to_login: to, amount: amt }, { idempotencyKey: uuid() });
      const m = 'Transfer completed.';
      Platform.OS === 'web' ? window.alert(m) : Alert.alert('Done', m);
      navigation.goBack();
    } catch (e) { setError(e.message || 'Transfer failed'); } finally { setBusy(false); }
  }

  const Picker = ({ label, value, onPick }) => (
    <View style={{ marginBottom: space.md }}>
      <Subtle style={{ marginBottom: 8 }}>{label}</Subtle>
      <View style={{ gap: 8 }}>
        {list.map((a) => {
          const on = value === a.login;
          return (
            <TouchableOpacity key={a.id} activeOpacity={0.85} onPress={() => onPick(a.login)}
              style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center',
                padding: 14, borderRadius: radius.md, borderWidth: 1,
                borderColor: on ? colors.accent : colors.border, backgroundColor: on ? colors.accentDim : colors.cardSolid }}>
              <View>
                <Text style={{ color: colors.fg, fontWeight: '700' }}>{a.label}</Text>
                <Subtle>#{a.login}</Subtle>
              </View>
              <Text style={{ color: colors.fg, fontWeight: '800' }}>{money(a.balance, a.currency)}</Text>
            </TouchableOpacity>
          );
        })}
      </View>
    </View>
  );

  return (
    <Screen>
      <Title style={{ marginBottom: space.lg }}>Internal Transfer</Title>
      {list.length < 2 ? (
        <Card><Subtle>You need at least two trading accounts to transfer between them.</Subtle></Card>
      ) : (
        <Card>
          <Picker label="From account" value={from} onPick={setFrom} />
          <Picker label="To account" value={to} onPick={setTo} />
          <Field label="Amount (USD)" keyboardType="decimal-pad" value={amount} onChangeText={setAmount} placeholder="0.00" />
          {error ? <Text style={{ color: colors.red, marginBottom: 8 }}>{error}</Text> : null}
          <Button title="Transfer" loading={busy} onPress={submit} />
        </Card>
      )}
    </Screen>
  );
}
