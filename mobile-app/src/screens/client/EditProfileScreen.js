import React, { useState, useEffect, useMemo } from 'react';
import { View, Text, ScrollView, StyleSheet } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Field, Button, Loader } from '../../components/ui';
import { api } from '../../api';
import { useFetch, invalidate } from '../../hooks';
import { radius, space } from '../../theme';
import { useTheme } from '../../ThemeContext';
import { useAuth } from '../../auth/AuthContext';

/** Edit personal details (contact fields; name/DOB are locked after KYC). */
export default function EditProfileScreen({ navigation }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const { refreshMe } = useAuth();
  const { data, loading } = useFetch('/client/profile');
  const [f, setF] = useState({ phone: '', city: '', address: '', country: '' });
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState('');
  const [error, setError] = useState('');
  const set = (k) => (v) => setF((s) => ({ ...s, [k]: v }));

  useEffect(() => {
    if (data) setF({ phone: data.phone || '', city: data.city || '', address: data.address || '', country: data.country || '' });
  }, [data]);

  if (loading) return <Loader text="Loading profile…" />;

  async function save() {
    setError(''); setMsg(''); setBusy(true);
    try {
      await api.put('/client/profile', f);
      invalidate('/client/profile');
      await refreshMe();
      setMsg('Profile updated');
    } catch (e) { setError(e.message || 'Could not save'); } finally { setBusy(false); }
  }

  return (
    <SafeAreaView style={st.screen} edges={['left', 'right']}>
      <ScrollView contentContainerStyle={{ padding: space.lg, paddingBottom: 40 }} keyboardShouldPersistTaps="handled">
        <View style={st.locked}>
          <Text style={st.lockedLbl}>Name</Text>
          <Text style={st.lockedVal}>{[data?.first_name, data?.last_name].filter(Boolean).join(' ') || '—'}</Text>
          <Text style={st.lockedLbl}>Email</Text>
          <Text style={st.lockedVal}>{data?.email}</Text>
          <Text style={st.lockedHint}>To change your name or email, contact support (identity-verified fields).</Text>
        </View>

        <Field label="Phone" keyboardType="phone-pad" value={f.phone} onChangeText={set('phone')} />
        <Field label="Country" value={f.country} onChangeText={set('country')} />
        <Field label="City" value={f.city} onChangeText={set('city')} />
        <Field label="Address" value={f.address} onChangeText={set('address')} multiline />

        {error ? <Text style={st.error}>{error}</Text> : null}
        {msg ? <Text style={st.ok}>{msg}</Text> : null}
        <Button title="Save Changes" onPress={save} loading={busy} />
      </ScrollView>
    </SafeAreaView>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.bg },
  locked: { backgroundColor: colors.cardAlt, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, padding: space.lg, marginBottom: space.lg },
  lockedLbl: { color: colors.fg3, fontSize: 11, fontWeight: '700', textTransform: 'uppercase', marginTop: 6 },
  lockedVal: { color: colors.fg, fontSize: 15, fontWeight: '700', marginTop: 2 },
  lockedHint: { color: colors.fg3, fontSize: 11, marginTop: 10, lineHeight: 15 },
  error: { color: colors.red, fontSize: 13, marginBottom: space.sm, fontWeight: '600' },
  ok: { color: colors.green, fontSize: 13, marginBottom: space.sm, fontWeight: '600' },
});
