import React, { useState, useMemo } from 'react';
import {
  View, Text, StyleSheet, KeyboardAvoidingView, Platform, TouchableOpacity, ScrollView, Alert,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Feather } from '@expo/vector-icons';
import { LinearGradient } from 'expo-linear-gradient';
import { useAuth } from '../auth/AuthContext';
import { useI18n } from '../i18n';
import { Field, Button } from '../components/ui';
import { gradients, radius, space } from '../theme';
import { useTheme } from '../ThemeContext';
import { APP_NAME, apiHost } from '../config';

export default function LoginScreen({ navigation }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const { login, submit2fa, bioLogin, isBiometricEnabled } = useAuth();
  const { t } = useI18n();
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [challenge, setChallenge] = useState(null);
  const [code, setCode] = useState('');
  const [bioOn, setBioOn] = useState(false);

  React.useEffect(() => { isBiometricEnabled().then(setBioOn); }, [isBiometricEnabled]);

  async function onBio() {
    setError('');
    try {
      const r = await bioLogin();
      if (!r.ok) setError('Biometric unlock cancelled');
    } catch (e) { setError(e.message || 'Biometric unlock failed — sign in with your password'); }
  }

  async function onLogin() {
    setError('');
    if (!email || !password) { setError('Please enter your credentials'); return; }
    setBusy(true);
    try {
      const res = await login({ role: 'client', email: email.trim().toLowerCase(), password });
      if (res.twofa) setChallenge(res.challenge);
    } catch (e) { setError(e.message || 'Login failed'); } finally { setBusy(false); }
  }

  async function onVerify() {
    setError('');
    setBusy(true);
    try { await submit2fa({ role: 'client', challenge, code: code.trim() }); }
    catch (e) { setError(e.message || 'Verification failed'); } finally { setBusy(false); }
  }

  const soon = (what) => {
    const m = `${what} is coming soon.`;
    Platform.OS === 'web' ? window.alert(m) : Alert.alert(APP_NAME, m);
  };

  return (
    <SafeAreaView style={st.wrap}>
      <KeyboardAvoidingView behavior={Platform.OS === 'ios' ? 'padding' : undefined} style={{ flex: 1 }}>
        <ScrollView contentContainerStyle={st.scroll} keyboardShouldPersistTaps="handled">
          <LinearGradient colors={gradients.primary} style={st.logoCircle}>
            <Feather name="trending-up" size={34} color="#04140F" />
          </LinearGradient>
          <Text style={st.welcome}>{t('login.welcome')}</Text>
          <Text style={st.sub}>{t('login.signin', { app: APP_NAME })}</Text>

          {!challenge ? (
            <View style={st.form}>
              <Field label={t('login.email')} placeholder="you@email.com" autoCapitalize="none"
                autoCorrect={false} keyboardType="email-address" value={email} onChangeText={setEmail} />
              <Field label={t('login.password')} placeholder="••••••••" secureTextEntry
                value={password} onChangeText={setPassword} onSubmitEditing={onLogin} />

              <View style={st.rowEnd}>
                <TouchableOpacity onPress={() => navigation.navigate('ForgotPassword')}>
                  <Text style={st.link}>{t('login.forgot')}</Text>
                </TouchableOpacity>
              </View>

              {error ? <Text style={st.error}>{error}</Text> : null}
              <Button title={t('login.cta')} onPress={onLogin} loading={busy} style={{ marginTop: space.sm }} />

              {bioOn ? (
                <TouchableOpacity style={st.bioBtn} onPress={onBio} activeOpacity={0.8}>
                  <Feather name="unlock" size={18} color={colors.accent} />
                  <Text style={st.bioTxt}>{t('login.bio')}</Text>
                </TouchableOpacity>
              ) : null}

              <View style={st.signupRow}>
                <Text style={st.muted}>{t('login.noacct')}</Text>
                <TouchableOpacity onPress={() => navigation.navigate('Register')}>
                  <Text style={st.link}>{t('login.signup')}</Text>
                </TouchableOpacity>
              </View>
            </View>
          ) : (
            <View style={st.form}>
              <Text style={st.twofaTitle}>Two-factor verification</Text>
              <Text style={st.sub}>Enter the 6-digit code from your authenticator app.</Text>
              <Field label="Authentication code" placeholder="000000" keyboardType="number-pad" maxLength={8}
                value={code} onChangeText={setCode} onSubmitEditing={onVerify}
                style={{ textAlign: 'center', letterSpacing: 6, fontSize: 20 }} />
              {error ? <Text style={st.error}>{error}</Text> : null}
              <Button title="VERIFY" onPress={onVerify} loading={busy} style={{ marginTop: space.sm }} />
              <Button title="Back" variant="ghost" onPress={() => { setChallenge(null); setCode(''); setError(''); }} />
            </View>
          )}

          <Text style={st.foot}>Secured with bcrypt + JWT · 2FA supported</Text>
          <Text style={st.foot}>Server: {apiHost()}</Text>
        </ScrollView>
      </KeyboardAvoidingView>
    </SafeAreaView>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  wrap: { flex: 1, backgroundColor: colors.bg },
  scroll: { flexGrow: 1, justifyContent: 'center', alignItems: 'center', padding: space.xl },
  logoCircle: {
    width: 84, height: 84, borderRadius: 42, alignItems: 'center', justifyContent: 'center',
    shadowColor: colors.primary, shadowOpacity: 0.2, shadowRadius: 12, shadowOffset: { width: 0, height: 4 }, elevation: 3,
  },
  welcome: { color: colors.fg, fontSize: 26, fontWeight: '800', marginTop: 20, letterSpacing: -0.4 },
  sub: { color: colors.fg2, fontSize: 14, marginTop: 6, textAlign: 'center' },
  form: { width: '100%', maxWidth: 420, marginTop: space.xl },
  rowEnd: { flexDirection: 'row', justifyContent: 'flex-end', marginBottom: space.md, marginTop: -4 },
  link: { color: colors.accent, fontSize: 13, fontWeight: '700' },
  error: { color: colors.red, fontSize: 13, marginBottom: space.sm, textAlign: 'center' },
  divider: { flexDirection: 'row', alignItems: 'center', marginVertical: space.lg },
  line: { flex: 1, height: 1, backgroundColor: colors.border },
  or: { color: colors.fg3, marginHorizontal: 12, fontSize: 13 },
  googleBtn: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 10, height: 50,
    borderRadius: radius.md, borderWidth: 1, borderColor: colors.borderIn, backgroundColor: colors.cardSolid },
  googleG: { color: '#4285F4', fontWeight: '900', fontSize: 18 },
  googleTxt: { color: colors.fg, fontWeight: '600', fontSize: 15 },
  bioBtn: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, marginTop: space.md, paddingVertical: 12, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, backgroundColor: colors.cardSolid },
  bioTxt: { color: colors.accent, fontWeight: '700', fontSize: 14 },
  signupRow: { flexDirection: 'row', justifyContent: 'center', alignItems: 'center', marginTop: space.xl },
  muted: { color: colors.fg2, fontSize: 14 },
  twofaTitle: { color: colors.fg, fontSize: 20, fontWeight: '800', marginBottom: 6, textAlign: 'center' },
  foot: { color: colors.fg3, fontSize: 11, textAlign: 'center', marginTop: space.lg },
});
