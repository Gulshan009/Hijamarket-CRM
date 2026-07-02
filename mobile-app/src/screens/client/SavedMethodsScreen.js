import React, { useState, useMemo } from 'react';
import { View, Text, ScrollView, TouchableOpacity, StyleSheet, RefreshControl, Modal, Platform, Alert } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Feather } from '@expo/vector-icons';
import { Field, Button, Loader, Empty, ErrorState } from '../../components/ui';
import { api } from '../../api';
import { useFetch, invalidate } from '../../hooks';
import { radius, space } from '../../theme';
import { useTheme } from '../../ThemeContext';

const TYPES = [
  { k: 'bank', l: 'Bank', icon: 'home' },
  { k: 'wallet', l: 'E-Wallet', icon: 'credit-card' },
  { k: 'crypto', l: 'Crypto', icon: 'hash' },
];

/** Saved payout methods for faster withdrawals. */
export default function SavedMethodsScreen() {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const { data, loading, error, refreshing, refetch } = useFetch('/client/saved-methods');
  const [open, setOpen] = useState(false);
  const list = data || [];

  async function remove(id) {
    const go = async () => { try { await api.raw.delete(`/client/saved-methods/${id}`); invalidate('/client/saved-methods'); refetch(); } catch (e) { msg(e.message); } };
    if (Platform.OS === 'web') { if (window.confirm('Remove this method?')) go(); }
    else Alert.alert('Remove', 'Remove this saved method?', [{ text: 'Cancel' }, { text: 'Remove', style: 'destructive', onPress: go }]);
  }

  if (loading) return <Loader text="Loading…" />;
  if (error) return <ErrorState message={error} onRetry={refetch} />;

  return (
    <SafeAreaView style={st.screen} edges={['left', 'right']}>
      <ScrollView contentContainerStyle={{ padding: space.lg, paddingBottom: 40 }}
        refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refetch} tintColor={colors.accent} />}>
        <Button title="Add Payment Method" icon="+" onPress={() => setOpen(true)} />
        {list.length === 0 ? (
          <View style={st.emptyCard}><Empty icon="💳" text="No saved methods yet" /></View>
        ) : list.map((m) => {
          const meta = TYPES.find((t) => t.k === m.type) || TYPES[0];
          return (
            <View key={m.id} style={st.card}>
              <View style={st.icon}><Feather name={meta.icon} size={18} color={colors.accent} /></View>
              <View style={{ flex: 1, marginLeft: 12 }}>
                <Text style={st.label}>{m.label}</Text>
                <Text style={st.sub}>{meta.l}{m.details?.last4 ? ` ····${m.details.last4}` : ''}{m.details?.iban ? ` · ${m.details.iban}` : ''}{m.details?.address ? ` · ${String(m.details.address).slice(0, 10)}…` : ''}</Text>
              </View>
              <TouchableOpacity onPress={() => remove(m.id)}><Feather name="trash-2" size={18} color={colors.fg3} /></TouchableOpacity>
            </View>
          );
        })}
      </ScrollView>
      <AddMethod visible={open} onClose={() => setOpen(false)} onDone={() => { setOpen(false); invalidate('/client/saved-methods'); refetch(); }} />
    </SafeAreaView>
  );
}

function AddMethod({ visible, onClose, onDone }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const [type, setType] = useState('bank');
  const [label, setLabel] = useState('');
  const [f1, setF1] = useState(''); // iban / wallet id / address
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  async function submit() {
    setError('');
    if (!label.trim()) { setError('Enter a label'); return; }
    const details = type === 'bank' ? { iban: f1 } : type === 'crypto' ? { address: f1 } : { wallet_id: f1 };
    setBusy(true);
    try { await api.post('/client/saved-methods', { type, label: label.trim(), details }); setLabel(''); setF1(''); onDone(); }
    catch (e) { setError(e.message); } finally { setBusy(false); }
  }

  const f1Label = type === 'bank' ? 'IBAN / Account number' : type === 'crypto' ? 'Wallet address' : 'Wallet ID / email';
  return (
    <Modal visible={visible} transparent animationType="slide" onRequestClose={onClose}>
      <View style={st.backdrop} />
      <View style={st.sheet}>
        <Text style={st.sheetTitle}>Add Payment Method</Text>
        <View style={st.typeRow}>
          {TYPES.map((t) => {
            const on = t.k === type;
            return (
              <TouchableOpacity key={t.k} onPress={() => setType(t.k)} activeOpacity={0.85}
                style={[st.type, on ? st.typeOn : st.typeOff]}>
                <Feather name={t.icon} size={16} color={on ? '#04140F' : colors.fg2} />
                <Text style={[st.typeTxt, { color: on ? '#04140F' : colors.fg }]}>{t.l}</Text>
              </TouchableOpacity>
            );
          })}
        </View>
        <Field label="Label" value={label} onChangeText={setLabel} placeholder="e.g. My main bank" />
        <Field label={f1Label} value={f1} onChangeText={setF1} autoCapitalize="none" />
        {error ? <Text style={st.err}>{error}</Text> : null}
        <Button title="Save Method" loading={busy} onPress={submit} />
        <Button title="Cancel" variant="ghost" onPress={onClose} />
      </View>
    </Modal>
  );
}

function msg(m) { Platform.OS === 'web' ? window.alert(m) : Alert.alert('Saved Methods', m); }

const makeStyles = (colors) => StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.bg },
  emptyCard: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, borderStyle: 'dashed', marginTop: space.md },
  card: { flexDirection: 'row', alignItems: 'center', backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.lg, marginTop: space.md },
  icon: { width: 40, height: 40, borderRadius: 10, backgroundColor: colors.accentDim, alignItems: 'center', justifyContent: 'center' },
  label: { color: colors.fg, fontWeight: '800', fontSize: 15 },
  sub: { color: colors.fg2, fontSize: 12, marginTop: 3 },
  backdrop: { ...StyleSheet.absoluteFillObject, backgroundColor: 'rgba(2,4,10,0.6)' },
  sheet: { position: 'absolute', left: 0, right: 0, bottom: 0, backgroundColor: colors.bg2, borderTopLeftRadius: 22, borderTopRightRadius: 22, padding: space.xl },
  sheetTitle: { color: colors.fg, fontSize: 18, fontWeight: '800', marginBottom: space.md },
  typeRow: { flexDirection: 'row', gap: 8, marginBottom: space.md },
  type: { flex: 1, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 6, paddingVertical: 11, borderRadius: radius.md, borderWidth: 1 },
  typeOn: { backgroundColor: colors.primary, borderColor: colors.primary },
  typeOff: { backgroundColor: colors.cardSolid, borderColor: colors.border },
  typeTxt: { fontWeight: '700', fontSize: 13 },
  err: { color: colors.red, fontSize: 13, marginBottom: 8, fontWeight: '600' },
});
