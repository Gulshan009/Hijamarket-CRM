import React, { useState, useMemo } from 'react';
import { View, Text, StyleSheet, Platform, Alert, TouchableOpacity } from 'react-native';
import { Feather } from '@expo/vector-icons';
import { Screen, Card, Title, Subtle, Field, Button, Loader, Badge } from '../../../components/ui';
import { useFetch } from '../../../hooks';
import { api } from '../../../api';
import { radius, space } from '../../../theme';
import { useTheme } from '../../../ThemeContext';

export default function SecurityScreen() {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const { data, loading, refetch } = useFetch('/client/security');
  const [step, setStep] = useState(null);     // setup | verify | disable
  const [secret, setSecret] = useState('');
  const [uri, setUri] = useState('');
  const [code, setCode] = useState('');
  const [backups, setBackups] = useState(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  if (loading) return <Loader />;
  const on = !!data?.two_factor_enabled;

  const alert = (m) => (Platform.OS === 'web' ? window.alert(m) : Alert.alert('Security', m));

  async function beginSetup() {
    setError(''); setBusy(true);
    try { const d = await api.post('/client/security/2fa/setup', {}); setSecret(d.data.secret); setUri(d.data.otpauth_uri); setStep('verify'); }
    catch (e) { setError(e.message); } finally { setBusy(false); }
  }
  async function enable() {
    setError(''); setBusy(true);
    try {
      const d = await api.post('/client/security/2fa/enable', { secret, code });
      setBackups(d.data.backup_codes); setCode(''); setStep(null); refetch();
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  }
  async function disable() {
    setError(''); setBusy(true);
    try { await api.post('/client/security/2fa/disable', { code }); setCode(''); setStep(null); alert('Two-factor disabled.'); refetch(); }
    catch (e) { setError(e.message); } finally { setBusy(false); }
  }
  function revokeAll() {
    const run = async () => { try { await api.post('/client/security/sessions/revoke-all', {}); alert('Signed out of all devices.'); } catch (e) { alert(e.message); } };
    Platform.OS === 'web' ? (window.confirm('Sign out of all devices? You will need to log in again.') && run())
      : Alert.alert('Sign out everywhere', 'You will need to log in again on all devices.', [{ text: 'Cancel' }, { text: 'Sign out', style: 'destructive', onPress: run }]);
  }

  return (
    <Screen onRefresh={refetch}>
      <Title style={{ marginBottom: space.lg }}>Security</Title>

      {/* 2FA */}
      <Card>
        <View style={{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' }}>
          <View style={{ flexDirection: 'row', alignItems: 'center', gap: 10 }}>
            <Feather name="shield" size={20} color={on ? colors.green : colors.fg2} />
            <Text style={{ color: colors.fg, fontWeight: '700', fontSize: 15 }}>Two-Factor Auth</Text>
          </View>
          <Badge label={on ? 'On' : 'Off'} tone={on ? colors.green : colors.fg3} />
        </View>
        <Subtle style={{ marginTop: 8 }}>Add an authenticator-app code to every login.</Subtle>

        {backups ? (
          <View style={st.backups}>
            <Text style={{ color: colors.fg, fontWeight: '800', marginBottom: 6 }}>Save your backup codes</Text>
            <Text style={{ color: colors.fg2, fontSize: 12, marginBottom: 8 }}>Each can be used once if you lose your device.</Text>
            <View style={{ flexDirection: 'row', flexWrap: 'wrap' }}>
              {backups.map((b) => <Text key={b} style={st.code}>{b}</Text>)}
            </View>
            <Button title="I've saved them" variant="secondary" onPress={() => setBackups(null)} style={{ marginTop: 10, height: 42 }} />
          </View>
        ) : step === 'verify' ? (
          <View style={{ marginTop: space.md }}>
            <Subtle>Add this key to your authenticator app (Google Authenticator, Authy):</Subtle>
            <TouchableOpacity onPress={() => { if (Platform.OS === 'web') { navigator.clipboard?.writeText(secret); alert('Key copied'); } }}>
              <Text style={st.secret}>{secret}</Text>
            </TouchableOpacity>
            <Field label="Enter the 6-digit code" keyboardType="number-pad" maxLength={6} value={code} onChangeText={setCode} style={{ letterSpacing: 6, textAlign: 'center' }} />
            {error ? <Text style={st.err}>{error}</Text> : null}
            <Button title="Enable 2FA" loading={busy} onPress={enable} />
            <Button title="Cancel" variant="ghost" onPress={() => { setStep(null); setError(''); }} />
          </View>
        ) : step === 'disable' ? (
          <View style={{ marginTop: space.md }}>
            <Field label="Enter your current 2FA code to disable" keyboardType="number-pad" maxLength={6} value={code} onChangeText={setCode} style={{ letterSpacing: 6, textAlign: 'center' }} />
            {error ? <Text style={st.err}>{error}</Text> : null}
            <Button title="Disable 2FA" variant="danger" loading={busy} onPress={disable} />
            <Button title="Cancel" variant="ghost" onPress={() => { setStep(null); setError(''); }} />
          </View>
        ) : (
          <Button title={on ? 'Disable 2FA' : 'Enable 2FA'} loading={busy}
            variant={on ? 'danger' : 'primary'} onPress={() => (on ? setStep('disable') : beginSetup())}
            style={{ marginTop: space.md }} />
        )}
      </Card>

      {/* Sessions */}
      <Text style={st.section}>Active App Sessions ({data?.active_sessions || 0})</Text>
      <Card>
        {(data?.sessions || []).slice(0, 8).map((s, i, arr) => (
          <View key={s.id} style={{ flexDirection: 'row', alignItems: 'center', paddingVertical: 10, borderBottomWidth: i === arr.length - 1 ? 0 : 1, borderBottomColor: colors.border }}>
            <Feather name="smartphone" size={18} color={colors.fg2} style={{ width: 28 }} />
            <View style={{ flex: 1 }}>
              <Text style={{ color: colors.fg, fontWeight: '600', fontSize: 13 }}>Session #{s.id}</Text>
              <Subtle>Active {String(s.last_used_at || s.created_at).slice(0, 16).replace('T', ' ')}</Subtle>
            </View>
          </View>
        ))}
        <Button title="Sign out of all devices" variant="secondary" onPress={revokeAll} style={{ marginTop: space.md, height: 44 }} />
      </Card>

      {/* Devices */}
      {(data?.devices || []).length > 0 && (
        <>
          <Text style={st.section}>Recent Logins</Text>
          <Card style={{ paddingVertical: 0 }}>
            {data.devices.slice(0, 6).map((d, i, arr) => (
              <View key={i} style={{ flexDirection: 'row', alignItems: 'center', paddingVertical: 11, borderBottomWidth: i === arr.length - 1 ? 0 : 1, borderBottomColor: colors.border }}>
                <Feather name={d.login_status === 'failed' ? 'alert-circle' : 'check-circle'} size={16} color={d.login_status === 'failed' ? colors.red : colors.green} style={{ width: 26 }} />
                <View style={{ flex: 1 }}>
                  <Text style={{ color: colors.fg, fontSize: 13 }}>{(d.os || 'Device')}{d.browser ? ' · ' + d.browser : ''}</Text>
                  <Subtle>{[d.city, d.country].filter(Boolean).join(', ') || d.ip_address} · {String(d.created_at).slice(0, 16).replace('T', ' ')}</Subtle>
                </View>
              </View>
            ))}
          </Card>
        </>
      )}
    </Screen>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  section: { color: colors.fg, fontSize: 16, fontWeight: '800', marginTop: space.xl, marginBottom: space.sm },
  secret: { color: colors.primary, fontWeight: '800', fontSize: 18, letterSpacing: 2, textAlign: 'center', paddingVertical: 12, backgroundColor: colors.primaryDim, borderRadius: radius.sm, marginVertical: 10 },
  backups: { marginTop: space.md, backgroundColor: colors.greenDim, borderRadius: radius.md, padding: space.md },
  code: { color: colors.fg, fontWeight: '700', fontSize: 13, width: '25%', paddingVertical: 4, fontFamily: Platform.OS === 'ios' ? 'Courier' : 'monospace' },
  err: { color: colors.red, marginBottom: 8 },
});
