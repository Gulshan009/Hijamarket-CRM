import React, { useState } from 'react';
import { View, Text, TouchableOpacity } from 'react-native';
import { Feather } from '@expo/vector-icons';
import { Screen, Card, Title, Subtle, Field, Button, Loader } from '../../components/ui';
import { useFetch, invalidate } from '../../hooks';
import { api, uuid } from '../../api';
import { track } from '../../analytics';
import { money, radius, space } from '../../theme';
import { useTheme } from '../../ThemeContext';

/** Shared deposit/withdraw form with a confirm step + success receipt. */
export default function MoneyForm({ navigation, mode }) {
  const { colors } = useTheme();
  const isDep = mode === 'deposit';
  const { data: accounts, loading } = useFetch('/client/accounts');
  const [login, setLogin] = useState(null);
  const [amount, setAmount] = useState('');
  const [method, setMethod] = useState('Bank Transfer');
  const [extra, setExtra] = useState('');
  const [stage, setStage] = useState('form');   // form | confirm | done
  const [confirmPw, setConfirmPw] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  if (loading) return <Loader />;
  const list = accounts || [];
  const selected = list.find((a) => a.login === login) || list[0];
  const accent = isDep ? colors.green : colors.orange;
  const amt = parseFloat(amount);

  function review() {
    setError('');
    if (!selected) { setError('No trading account available'); return; }
    if (!amt || amt <= 0) { setError('Enter a valid amount'); return; }
    if (!isDep && selected.live && amt > selected.balance) { setError('Amount exceeds available balance'); return; }
    setStage('confirm');
  }

  async function submit() {
    setError('');
    if (!isDep && !confirmPw) { setError('Enter your password to confirm'); return; }
    setBusy(true);
    const idem = uuid(); // stable across token-refresh retries → never double-submits
    try {
      const url = isDep ? '/client/deposits' : '/client/withdrawals';
      const body = isDep
        ? { mt5_login: selected.login, amount: amt, method, reference: extra }
        : { mt5_login: selected.login, amount: amt, method, account_number: extra, account_name: '', confirm_password: confirmPw };
      track(isDep ? 'deposit_submitted' : 'withdraw_submitted', { amount: amt });
      await api.post(url, body, { idempotencyKey: idem });
      invalidate('/client/'); // refresh dashboard/accounts/transactions next view
      setConfirmPw('');
      setStage('done');
    } catch (e) {
      setError(e.message || 'Submission failed');
      setStage('confirm');
    } finally {
      setBusy(false);
    }
  }

  // ── Receipt ─────────────────────────────────────────────────────────────────
  if (stage === 'done') {
    return (
      <Screen>
        <View style={{ alignItems: 'center', paddingVertical: space.xxl }}>
          <View style={{ width: 84, height: 84, borderRadius: 42, backgroundColor: colors.greenDim,
            alignItems: 'center', justifyContent: 'center' }}>
            <Feather name="check" size={40} color={colors.green} />
          </View>
          <Title style={{ marginTop: 18 }}>Request Submitted</Title>
          <Subtle style={{ textAlign: 'center', marginTop: 8 }}>
            Your {isDep ? 'deposit' : 'withdrawal'} of {money(amt)} is pending review.
          </Subtle>
        </View>
        <Card>
          <Row label="Type" value={isDep ? 'Deposit' : 'Withdrawal'} />
          <Row label="Account" value={`#${selected.login}`} />
          <Row label="Amount" value={money(amt)} accent={accent} />
          <Row label="Method" value={method} last />
        </Card>
        <Button title="Done" onPress={() => navigation.goBack()} style={{ marginTop: space.lg }} />
      </Screen>
    );
  }

  // ── Confirm ───────────────────────────────────────────────────────────────────
  if (stage === 'confirm') {
    return (
      <Screen>
        <Title style={{ marginBottom: space.lg }}>Confirm {isDep ? 'Deposit' : 'Withdrawal'}</Title>
        <Card>
          <Row label="From account" value={`${selected.label} · #${selected.login}`} />
          <Row label="Amount" value={money(amt)} accent={accent} />
          <Row label="Method" value={method} />
          {extra ? <Row label={isDep ? 'Reference' : 'Destination'} value={extra} last={isDep} /> : null}
        </Card>
        {!isDep ? (
          <Card style={{ marginTop: space.md }}>
            <Field label="Confirm your password" placeholder="••••••••" secureTextEntry
              value={confirmPw} onChangeText={setConfirmPw} />
            <Subtle>For your security, withdrawals require password confirmation.</Subtle>
          </Card>
        ) : null}
        {error ? <Text style={{ color: colors.red, marginTop: space.md, textAlign: 'center' }}>{error}</Text> : null}
        <Button title={`Confirm ${isDep ? 'Deposit' : 'Withdrawal'}`} loading={busy} onPress={submit}
          style={{ backgroundColor: accent, marginTop: space.lg }} />
        <Button title="Back" variant="ghost" onPress={() => setStage('form')} />
      </Screen>
    );
  }

  // ── Form ──────────────────────────────────────────────────────────────────────
  return (
    <Screen>
      <Title style={{ marginBottom: space.lg }}>{isDep ? 'Deposit Funds' : 'Withdraw Funds'}</Title>

      <Subtle>Select account</Subtle>
      <View style={{ marginTop: 8, marginBottom: space.lg, gap: 8 }}>
        {list.map((a) => {
          const on = (selected && a.login === selected.login);
          return (
            <TouchableOpacity key={a.id} activeOpacity={0.8} onPress={() => setLogin(a.login)}
              style={{ padding: 14, borderRadius: radius.md, borderWidth: 1,
                borderColor: on ? accent : colors.border, backgroundColor: on ? accent + '14' : colors.card,
                flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' }}>
              <View>
                <Text style={{ color: colors.fg, fontWeight: '700' }}>{a.label}</Text>
                <Subtle>#{a.login}</Subtle>
              </View>
              <Text style={{ color: accent, fontWeight: '800' }}>{money(a.balance, a.currency)}</Text>
            </TouchableOpacity>
          );
        })}
      </View>

      <Card>
        <Field label="Amount (USD)" placeholder="0.00" keyboardType="decimal-pad" value={amount} onChangeText={setAmount} />
        <Field label="Method" placeholder="Bank Transfer" value={method} onChangeText={setMethod} />
        <Field label={isDep ? 'Reference (optional)' : 'Account / wallet number'}
          placeholder={isDep ? 'Transaction ref' : 'Where to send funds'} value={extra} onChangeText={setExtra} />
        {!isDep && selected ? <Subtle style={{ marginBottom: space.sm }}>Available: {money(selected.balance)}</Subtle> : null}
        {error ? <Text style={{ color: colors.red, marginBottom: 8 }}>{error}</Text> : null}
        <Button title="Continue" onPress={review} style={{ backgroundColor: accent }} />
      </Card>

      <Text style={{ color: colors.fg3, fontSize: 12, marginTop: space.lg, textAlign: 'center' }}>
        Requests are reviewed by our finance team before being applied to your MT5 account.
      </Text>
    </Screen>
  );
}

function Row({ label, value, accent, last }) {
  const { colors } = useTheme();
  return (
    <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center',
      paddingVertical: 12, borderBottomWidth: last ? 0 : 1, borderBottomColor: colors.border }}>
      <Text style={{ color: colors.fg2, fontSize: 14 }}>{label}</Text>
      <Text style={{ color: accent || colors.fg, fontSize: 14, fontWeight: '700', maxWidth: '60%', textAlign: 'right' }}>{value}</Text>
    </View>
  );
}
