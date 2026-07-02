import React, { useState, useMemo } from 'react';
import { View, Text, StyleSheet, KeyboardAvoidingView, Platform, TouchableOpacity, ScrollView } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Feather } from '@expo/vector-icons';
import { Field, Button } from '../components/ui';
import { space } from '../theme';
import { useTheme } from '../ThemeContext';
import axios from 'axios';
import { API_BASE } from '../config';

/** Email verification: confirm the 6-digit code sent at registration. */
export default function VerifyEmailScreen({ route, navigation }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const email = route.params?.email || '';
  const [code, setCode] = useState('');
  const [busy, setBusy] = useState(false);
  const [resending, setResending] = useState(false);
  const [error, setError] = useState('');
  const [done, setDone] = useState(false);
  const [info, setInfo] = useState('');

  async function verify() {
    setError('');
    if (code.trim().length < 6) { setError('Enter the 6-digit code'); return; }
    setBusy(true);
    try {
      await axios.post(`${API_BASE}/auth/verify-email`, { email, code: code.trim() }, { timeout: 15000 });
      setDone(true);
    } catch (e) { setError(e.response?.data?.message || 'Verification failed'); } finally { setBusy(false); }
  }

  async function resend() {
    setInfo(''); setError(''); setResending(true);
    try {
      await axios.post(`${API_BASE}/auth/resend-verification`, { email }, { timeout: 15000 });
      setInfo('A new code has been sent.');
    } catch { setInfo('A new code has been sent.'); } finally { setResending(false); }
  }

  if (done) {
    return (
      <SafeAreaView style={st.wrap}>
        <View style={st.center}>
          <View style={st.okIcon}><Feather name="check" size={34} color="#fff" /></View>
          <Text style={st.title}>Email Verified</Text>
          <Text style={st.sub}>Your account is pending approval. We'll notify you once it's active — you can sign in now to track its status.</Text>
          <Button title="Go to Sign In" onPress={() => navigation.replace('Login')} style={{ marginTop: space.xl, alignSelf: 'stretch' }} />
        </View>
      </SafeAreaView>
    );
  }

  return (
    <SafeAreaView style={st.wrap}>
      <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} style={{ flex: 1 }}>
        <ScrollView contentContainerStyle={st.scroll} keyboardShouldPersistTaps="handled">
          <View style={st.mailIcon}><Feather name="mail" size={30} color={colors.accent} /></View>
          <Text style={st.title}>Verify your email</Text>
          <Text style={st.sub}>We sent a 6-digit code to{'\n'}<Text style={{ fontWeight: '700', color: colors.fg }}>{email}</Text></Text>

          <View style={st.form}>
            <Field label="Verification code" placeholder="000000" keyboardType="number-pad" maxLength={6}
              value={code} onChangeText={setCode} onSubmitEditing={verify}
              style={{ textAlign: 'center', letterSpacing: 8, fontSize: 22 }} />
            {error ? <Text style={st.error}>{error}</Text> : null}
            {info ? <Text style={st.info}>{info}</Text> : null}
            <Button title="VERIFY" onPress={verify} loading={busy} style={{ marginTop: space.sm }} />
            <TouchableOpacity onPress={resend} disabled={resending} style={{ marginTop: space.lg, alignSelf: 'center' }}>
              <Text style={st.link}>{resending ? 'Sending…' : "Didn't get it? Resend code"}</Text>
            </TouchableOpacity>
          </View>
        </ScrollView>
      </KeyboardAvoidingView>
    </SafeAreaView>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.bg },
  scroll: { flexGrow: 1, justifyContent: 'center', alignItems: 'center', padding: space.xl },
  center: { flex: 1, justifyContent: 'center', alignItems: 'center', padding: space.xl },
  mailIcon: { width: 72, height: 72, borderRadius: 36, backgroundColor: colors.accentDim, alignItems: 'center', justifyContent: 'center' },
  okIcon: { width: 72, height: 72, borderRadius: 36, backgroundColor: colors.green, alignItems: 'center', justifyContent: 'center' },
  title: { color: colors.fg, fontSize: 24, fontWeight: '800', marginTop: 16 },
  sub: { color: colors.fg2, fontSize: 14, marginTop: 8, textAlign: 'center', lineHeight: 20 },
  form: { width: '100%', maxWidth: 420, marginTop: space.xl },
  error: { color: colors.red, fontSize: 13, marginBottom: space.sm, textAlign: 'center' },
  info: { color: colors.green, fontSize: 13, marginBottom: space.sm, textAlign: 'center' },
  link: { color: colors.accent, fontSize: 14, fontWeight: '700' },
});
