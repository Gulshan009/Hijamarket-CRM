import React, { useState, useMemo } from 'react';
import {
  View, Text, StyleSheet, KeyboardAvoidingView, Platform, TouchableOpacity, ScrollView,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Feather } from '@expo/vector-icons';
import { LinearGradient } from 'expo-linear-gradient';
import { Field, Button } from '../components/ui';
import { gradients, space } from '../theme';
import { useTheme } from '../ThemeContext';
import { APP_NAME } from '../config';
import axios from 'axios';
import { API_BASE } from '../config';

/** Self-service registration. On success it routes to email verification. */
export default function RegisterScreen({ navigation }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const [f, setF] = useState({ first_name: '', last_name: '', email: '', phone: '', country: '', password: '', confirm: '', referral_code: '' });
  const [agree, setAgree] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const set = (k) => (v) => setF((s) => ({ ...s, [k]: v }));

  async function submit() {
    setError('');
    if (!f.first_name || !f.last_name || !f.email || !f.password) { setError('Please fill in all required fields'); return; }
    if (f.password.length < 8) { setError('Password must be at least 8 characters'); return; }
    if (f.password !== f.confirm) { setError('Passwords do not match'); return; }
    if (!agree) { setError('Please accept the Terms and Risk Disclosure'); return; }
    setBusy(true);
    try {
      await axios.post(`${API_BASE}/auth/register`, {
        first_name: f.first_name.trim(), last_name: f.last_name.trim(),
        email: f.email.trim().toLowerCase(), phone: f.phone.trim(), country: f.country.trim(),
        password: f.password, referral_code: f.referral_code.trim(),
      }, { timeout: 15000 });
      navigation.replace('VerifyEmail', { email: f.email.trim().toLowerCase() });
    } catch (e) {
      setError(e.response?.data?.message || 'Registration failed. Please try again.');
    } finally { setBusy(false); }
  }

  return (
    <SafeAreaView style={st.wrap}>
      <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} style={{ flex: 1 }}>
        <ScrollView contentContainerStyle={st.scroll} keyboardShouldPersistTaps="handled">
          <LinearGradient colors={gradients.primary} style={st.logoCircle}>
            <Feather name="user-plus" size={28} color="#04140F" />
          </LinearGradient>
          <Text style={st.title}>Open an Account</Text>
          <Text style={st.sub}>Join {APP_NAME} in a minute</Text>

          <View style={st.form}>
            <View style={{ flexDirection: 'row', gap: 12 }}>
              <View style={{ flex: 1 }}><Field label="First name *" value={f.first_name} onChangeText={set('first_name')} /></View>
              <View style={{ flex: 1 }}><Field label="Last name *" value={f.last_name} onChangeText={set('last_name')} /></View>
            </View>
            <Field label="Email *" autoCapitalize="none" keyboardType="email-address" autoCorrect={false} value={f.email} onChangeText={set('email')} />
            <Field label="Phone" keyboardType="phone-pad" value={f.phone} onChangeText={set('phone')} />
            <Field label="Country" value={f.country} onChangeText={set('country')} />
            <View style={{ flexDirection: 'row', gap: 12 }}>
              <View style={{ flex: 1 }}><Field label="Password *" secureTextEntry value={f.password} onChangeText={set('password')} /></View>
              <View style={{ flex: 1 }}><Field label="Confirm *" secureTextEntry value={f.confirm} onChangeText={set('confirm')} /></View>
            </View>
            <Field label="Referral code (optional)" autoCapitalize="characters" value={f.referral_code} onChangeText={set('referral_code')} />

            <TouchableOpacity style={st.agree} activeOpacity={0.7} onPress={() => setAgree((a) => !a)}>
              <View style={[st.box, agree && st.boxOn]}>{agree ? <Feather name="check" size={14} color="#04140F" /> : null}</View>
              <Text style={st.agreeTxt}>I agree to the Terms & Conditions and acknowledge the Risk Disclosure — trading involves substantial risk of loss.</Text>
            </TouchableOpacity>

            {error ? <Text style={st.error}>{error}</Text> : null}
            <Button title="CREATE ACCOUNT" onPress={submit} loading={busy} style={{ marginTop: space.sm }} />
            <View style={st.footRow}>
              <Text style={st.muted}>Already have an account? </Text>
              <TouchableOpacity onPress={() => navigation.goBack()}><Text style={st.link}>Sign in</Text></TouchableOpacity>
            </View>
          </View>
        </ScrollView>
      </KeyboardAvoidingView>
    </SafeAreaView>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.bg },
  scroll: { flexGrow: 1, justifyContent: 'center', alignItems: 'center', padding: space.xl },
  logoCircle: { width: 72, height: 72, borderRadius: 36, alignItems: 'center', justifyContent: 'center' },
  title: { color: colors.fg, fontSize: 24, fontWeight: '800', marginTop: 16 },
  sub: { color: colors.fg2, fontSize: 14, marginTop: 6 },
  form: { width: '100%', maxWidth: 460, marginTop: space.xl },
  agree: { flexDirection: 'row', gap: 10, alignItems: 'flex-start', marginTop: 4, marginBottom: space.md },
  box: { width: 22, height: 22, borderRadius: 6, borderWidth: 1, borderColor: colors.borderIn, alignItems: 'center', justifyContent: 'center', marginTop: 1 },
  boxOn: { backgroundColor: colors.primary, borderColor: colors.primary },
  agreeTxt: { color: colors.fg2, fontSize: 12, flex: 1, lineHeight: 17 },
  error: { color: colors.red, fontSize: 13, marginBottom: space.sm, textAlign: 'center' },
  footRow: { flexDirection: 'row', justifyContent: 'center', marginTop: space.lg },
  muted: { color: colors.fg2, fontSize: 14 },
  link: { color: colors.accent, fontSize: 14, fontWeight: '700' },
});
