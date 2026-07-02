import React, { useState, useMemo } from 'react';
import { View, Text, StyleSheet, Platform, Alert } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import axios from 'axios';
import { Field, Button, Title, Subtle } from '../components/ui';
import { API_BASE } from '../config';
import { space } from '../theme';
import { useTheme } from '../ThemeContext';

/** Two-step password reset: request a code by email, then set a new password. */
export default function ForgotPasswordScreen({ navigation }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const [step, setStep] = useState('request'); // request | reset
  const [email, setEmail] = useState('');
  const [code, setCode] = useState('');
  const [pw, setPw] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [info, setInfo] = useState('');

  async function requestCode() {
    setError(''); setInfo('');
    if (!email) { setError('Enter your email'); return; }
    setBusy(true);
    try {
      const { data } = await axios.post(`${API_BASE}/auth/forgot-password`, { email: email.trim().toLowerCase() });
      setInfo(data?.message || 'If that email is registered, a reset code has been sent.');
      setStep('reset');
    } catch (e) {
      setError('Could not send reset code. Please try again.');
    } finally { setBusy(false); }
  }

  async function resetPassword() {
    setError(''); setInfo('');
    if (!code || pw.length < 8) { setError('Enter the code and a new password (min 8 chars)'); return; }
    setBusy(true);
    try {
      await axios.post(`${API_BASE}/auth/reset-password`, {
        email: email.trim().toLowerCase(), code: code.trim(), new_password: pw,
      });
      const msg = 'Password updated. Please sign in with your new password.';
      Platform.OS === 'web' ? window.alert(msg) : Alert.alert('Done', msg);
      navigation.goBack();
    } catch (e) {
      setError(e.response?.data?.message || 'Invalid or expired code');
    } finally { setBusy(false); }
  }

  return (
    <SafeAreaView style={st.wrap}>
      <View style={st.body}>
        <Title>Reset password</Title>
        {step === 'request' ? (
          <>
            <Subtle style={{ marginTop: 6, marginBottom: space.lg }}>
              Enter your account email and we'll send you a 6-digit reset code.
            </Subtle>
            <Field label="Email Address" placeholder="you@email.com" autoCapitalize="none"
              keyboardType="email-address" value={email} onChangeText={setEmail} />
            {error ? <Text style={st.err}>{error}</Text> : null}
            <Button title="Send Reset Code" loading={busy} onPress={requestCode} style={{ marginTop: space.sm }} />
          </>
        ) : (
          <>
            <Subtle style={{ marginTop: 6, marginBottom: space.lg }}>
              {info || `Enter the code sent to ${email} and choose a new password.`}
            </Subtle>
            <Field label="Reset code" placeholder="000000" keyboardType="number-pad" maxLength={6}
              value={code} onChangeText={setCode} style={{ letterSpacing: 6, textAlign: 'center', fontSize: 20 }} />
            <Field label="New password" placeholder="At least 8 characters" secureTextEntry value={pw} onChangeText={setPw} />
            {error ? <Text style={st.err}>{error}</Text> : null}
            <Button title="Update Password" loading={busy} onPress={resetPassword} style={{ marginTop: space.sm }} />
            <Button title="Resend code" variant="ghost" onPress={requestCode} />
          </>
        )}
        <Button title="Back to sign in" variant="ghost" onPress={() => navigation.goBack()} />
      </View>
    </SafeAreaView>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.bg },
  body: { flex: 1, justifyContent: 'center', padding: space.xl, maxWidth: 460, width: '100%', alignSelf: 'center' },
  err: { color: colors.red, fontSize: 13, marginBottom: space.sm, textAlign: 'center' },
});
