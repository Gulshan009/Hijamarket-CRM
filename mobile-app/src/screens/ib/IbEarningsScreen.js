import React, { useState } from 'react';
import { View, Text, Modal } from 'react-native';
import { Screen, Card, Title, Subtle, Loader, Badge, Empty, Button, Field, SectionHeader } from '../../components/ui';
import { useFetch } from '../../hooks';
import { api } from '../../api';
import { money, space, radius } from '../../theme';
import { useTheme } from '../../ThemeContext';

/** Combined commissions ledger + wallet + withdrawal request. */
export default function IbEarningsScreen() {
  const { colors } = useTheme();
  const commissions = useFetch('/ib/commissions');
  const wallet = useFetch('/ib/wallet');
  const [open, setOpen] = useState(false);

  if (commissions.loading || wallet.loading) return <Loader />;
  const w = wallet.data?.wallet || {};
  const comms = commissions.data || [];

  const refresh = () => { commissions.refetch(); wallet.refetch(); };

  return (
    <Screen refreshing={commissions.refreshing} onRefresh={refresh}>
      <Title style={{ marginBottom: space.lg }}>Earnings</Title>

      <Card style={{ backgroundColor: colors.green + '12', borderColor: colors.green + '40' }}>
        <Subtle>Commission balance</Subtle>
        <Text style={{ color: colors.fg, fontSize: 30, fontWeight: '900', marginTop: 4 }}>{money(w.comm_balance)}</Text>
        <Button title="Request Withdrawal" onPress={() => setOpen(true)}
          style={{ backgroundColor: colors.green, marginTop: space.md }} />
      </Card>

      <SectionHeader>Commission history</SectionHeader>
      {comms.length === 0 ? <Empty icon="💰" text="No commissions yet" /> : null}
      {comms.length > 0 && (
        <Card style={{ paddingVertical: 0 }}>
          {comms.slice(0, 50).map((c, i) => (
            <View key={c.id} style={{ flexDirection: 'row', alignItems: 'center', paddingVertical: 12,
              borderBottomWidth: i === Math.min(comms.length, 50) - 1 ? 0 : 1, borderBottomColor: colors.border }}>
              <View style={{ flex: 1 }}>
                <Text style={{ color: colors.fg, fontWeight: '600' }}>
                  {c.client_name?.trim() || `Client #${c.client_id}`}
                </Text>
                <Subtle>{c.symbol || c.commission_type} · {c.lots ? c.lots + ' lots' : ''} · L{c.level}</Subtle>
              </View>
              <View style={{ alignItems: 'flex-end' }}>
                <Text style={{ color: colors.green, fontWeight: '800' }}>{money(c.amount)}</Text>
                <Badge label={c.status} />
              </View>
            </View>
          ))}
        </Card>
      )}

      <WithdrawModal visible={open} balance={Number(w.comm_balance || 0)}
        onClose={() => setOpen(false)} onDone={() => { setOpen(false); refresh(); }} />
    </Screen>
  );
}

function WithdrawModal({ visible, balance, onClose, onDone }) {
  const { colors } = useTheme();
  const [amount, setAmount] = useState('');
  const [bank, setBank] = useState('');
  const [acct, setAcct] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  async function submit() {
    setError('');
    const amt = parseFloat(amount);
    if (!amt || amt <= 0) { setError('Enter a valid amount'); return; }
    if (amt > balance) { setError('Amount exceeds your balance'); return; }
    setBusy(true);
    try {
      await api.post('/ib/withdrawals', { amount: amt, method: 'bank', bank_name: bank, account_number: acct });
      onDone();
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  }

  return (
    <Modal visible={visible} animationType="slide" transparent onRequestClose={onClose}>
      <View style={{ flex: 1, backgroundColor: '#000a', justifyContent: 'flex-end' }}>
        <View style={{ backgroundColor: colors.bg2, borderTopLeftRadius: radius.lg, borderTopRightRadius: radius.lg, padding: space.xl }}>
          <Title style={{ marginBottom: 4 }}>Withdraw Commission</Title>
          <Subtle style={{ marginBottom: space.lg }}>Available: {money(balance)}</Subtle>
          <Field label="Amount (USD)" keyboardType="decimal-pad" value={amount} onChangeText={setAmount} />
          <Field label="Bank name" value={bank} onChangeText={setBank} />
          <Field label="Account number" value={acct} onChangeText={setAcct} />
          {error ? <Text style={{ color: colors.red, marginBottom: 8 }}>{error}</Text> : null}
          <Button title="Submit Request" loading={busy} onPress={submit} style={{ backgroundColor: colors.green }} />
          <Button title="Cancel" variant="ghost" onPress={onClose} />
        </View>
      </View>
    </Modal>
  );
}
