import React, { useState } from 'react';
import { View, Text, TouchableOpacity, Alert, Platform } from 'react-native';
import { Screen, Card, Title, Subtle, Loader, Empty, Button } from '../../components/ui';
import { useFetch } from '../../hooks';
import { api } from '../../api';
import { money, space, radius } from '../../theme';
import { useTheme } from '../../ThemeContext';

/** Approve / reject pending deposits and withdrawals. Approve posts to MT5. */
export default function AdminApprovalsScreen() {
  const { colors } = useTheme();
  const [tab, setTab] = useState('deposits');
  const dep = useFetch('/admin/deposits', { status: 'pending' });
  const wd = useFetch('/admin/withdrawals', { status: 'pending' });
  const [busyId, setBusyId] = useState(null);

  const active = tab === 'deposits' ? dep : wd;
  const list = active.data || [];

  function confirm(title, msg, onYes) {
    if (Platform.OS === 'web') { if (window.confirm(`${title}\n${msg}`)) onYes(); }
    else Alert.alert(title, msg, [{ text: 'Cancel' }, { text: 'Confirm', onPress: onYes }]);
  }

  async function act(kind, id, action) {
    setBusyId(id);
    try {
      await api.post(`/admin/${kind}/${id}/${action}`, action === 'reject' ? { reason: 'Reviewed in app' } : {});
      kind === 'deposits' ? dep.refetch() : wd.refetch();
    } catch (e) {
      const m = e.message || 'Action failed';
      Platform.OS === 'web' ? window.alert(m) : Alert.alert('Error', m);
    } finally { setBusyId(null); }
  }

  return (
    <Screen refreshing={active.refreshing} onRefresh={active.refetch}>
      <Title style={{ marginBottom: space.md }}>Approvals</Title>

      <View style={{ flexDirection: 'row', backgroundColor: colors.card, borderRadius: radius.md, padding: 4, marginBottom: space.lg }}>
        {[['deposits', `Deposits (${(dep.data || []).length})`], ['withdrawals', `Withdrawals (${(wd.data || []).length})`]].map(([k, label]) => (
          <TouchableOpacity key={k} onPress={() => setTab(k)} style={{ flex: 1, paddingVertical: 10, borderRadius: radius.sm,
            backgroundColor: tab === k ? colors.primary : 'transparent', alignItems: 'center' }}>
            <Text style={{ color: tab === k ? '#04140F' : colors.fg2, fontWeight: '700', fontSize: 13 }}>{label}</Text>
          </TouchableOpacity>
        ))}
      </View>

      {active.loading ? <Loader /> : null}
      {!active.loading && list.length === 0 ? <Empty icon="✅" text="No pending items" /> : null}

      {list.map((it) => {
        const kind = tab;
        return (
          <Card key={it.id} style={{ marginBottom: space.md }}>
            <View style={{ flexDirection: 'row', justifyContent: 'space-between' }}>
              <View style={{ flex: 1 }}>
                <Text style={{ color: colors.fg, fontWeight: '800', fontSize: 16 }}>{money(it.amount, it.currency)}</Text>
                <Subtle>{it.client_name?.trim() || it.email}</Subtle>
                <Subtle>#{it.mt5_login} · {it.method}{it.bank_name ? ' · ' + it.bank_name : ''}</Subtle>
              </View>
              <Subtle>{String(it.created_at).slice(5, 16).replace('T', ' ')}</Subtle>
            </View>
            <View style={{ flexDirection: 'row', gap: 10, marginTop: space.md }}>
              <Button title="Approve" loading={busyId === it.id} style={{ flex: 1, height: 42, backgroundColor: colors.green }}
                onPress={() => confirm('Approve', `Post ${money(it.amount)} to MT5 #${it.mt5_login}?`, () => act(kind, it.id, 'approve'))} />
              <Button title="Reject" variant="danger" style={{ flex: 1, height: 42 }}
                onPress={() => confirm('Reject', 'Reject this request?', () => act(kind, it.id, 'reject'))} />
            </View>
          </Card>
        );
      })}
    </Screen>
  );
}
