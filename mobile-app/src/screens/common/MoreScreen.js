import React, { useState } from 'react';
import { View, Text, TouchableOpacity, Modal, Alert, Platform, Switch } from 'react-native';
import { Screen, Card, Title, Subtle, Button, Field } from '../../components/ui';
import { useAuth } from '../../auth/AuthContext';
import { useI18n, LANGUAGES } from '../../i18n';
import { api } from '../../api';
import { radius, space, roleAccent } from '../../theme';
import { useTheme } from '../../ThemeContext';

/**
 * Account hub shown on the last tab for every role: profile summary, change
 * password, and logout. `menu` lets each role add extra navigation links.
 */
export default function MoreScreen({ navigation, menu = [] }) {
  const { colors } = useTheme();
  const { user, role, logout, enableBio, disableBio, isBiometricEnabled } = useAuth();
  const { t, lang, setLang } = useI18n();
  const [pwOpen, setPwOpen] = useState(false);
  const [langOpen, setLangOpen] = useState(false);
  const [bioOn, setBioOn] = useState(false);
  const accent = roleAccent[role] || colors.primary;
  const curLang = LANGUAGES.find((l) => l.code === lang)?.label || 'English';

  React.useEffect(() => { isBiometricEnabled?.().then(setBioOn); }, [isBiometricEnabled]);

  async function toggleBio() {
    if (bioOn) { await disableBio(); setBioOn(false); return; }
    const ok = await enableBio();
    if (ok) setBioOn(true);
    else {
      const m = 'Biometric login is unavailable — enable Face ID / fingerprint on your device first.';
      Platform.OS === 'web' ? window.alert(m) : Alert.alert('Biometrics', m);
    }
  }

  function confirmLogout() {
    const go = () => logout();
    if (Platform.OS === 'web') { if (window.confirm('Log out?')) go(); }
    else Alert.alert('Log out', 'Are you sure?', [{ text: 'Cancel' }, { text: 'Log out', style: 'destructive', onPress: go }]);
  }

  return (
    <Screen>
      <Title style={{ marginBottom: space.lg }}>Account</Title>

      <Card style={{ alignItems: 'center', paddingVertical: space.xl }}>
        <View style={{ width: 72, height: 72, borderRadius: 36, backgroundColor: accent + '22',
          alignItems: 'center', justifyContent: 'center', borderWidth: 1, borderColor: accent + '55' }}>
          <Text style={{ fontSize: 28, color: accent, fontWeight: '800' }}>
            {(user?.name || user?.email || '?').slice(0, 1).toUpperCase()}
          </Text>
        </View>
        <Text style={{ color: colors.fg, fontSize: 18, fontWeight: '800', marginTop: 12 }}>
          {user?.name || user?.username || 'User'}
        </Text>
        <Subtle>{user?.email || ''}</Subtle>
        <View style={{ marginTop: 8, paddingHorizontal: 12, paddingVertical: 4, borderRadius: radius.pill,
          backgroundColor: accent + '22' }}>
          <Text style={{ color: accent, fontWeight: '700', textTransform: 'capitalize', fontSize: 12 }}>
            {role} account
          </Text>
        </View>
      </Card>

      <View style={{ marginTop: space.lg }}>
        {menu.map((m) => (
          <MenuItem key={m.label} icon={m.icon} label={m.label} onPress={() => navigation.navigate(m.route)} />
        ))}
        <MenuItem icon="🔒" label={t('more.changePw')} onPress={() => setPwOpen(true)} />
        <MenuItem icon="🌐" label={`${t('more.language')} · ${curLang}`} onPress={() => setLangOpen(true)} />
        <View style={{ flexDirection: 'row', alignItems: 'center', paddingVertical: 16, borderBottomWidth: 1, borderBottomColor: colors.border }}>
          <Text style={{ fontSize: 18, width: 30 }}>🛡️</Text>
          <Text style={{ color: colors.fg, fontSize: 15, flex: 1, fontWeight: '600' }}>Biometric login</Text>
          <Switch value={bioOn} onValueChange={toggleBio} trackColor={{ true: accent }} />
        </View>
      </View>

      <Button title={t('more.logout')} variant="danger" onPress={confirmLogout} style={{ marginTop: space.xl }} />
      <Text style={{ color: colors.fg3, fontSize: 11, textAlign: 'center', marginTop: space.lg }}>
        HijaMarket · v1.0.0
      </Text>

      <ChangePasswordModal visible={pwOpen} onClose={() => setPwOpen(false)} />

      <Modal visible={langOpen} animationType="slide" transparent onRequestClose={() => setLangOpen(false)}>
        <View style={{ flex: 1, backgroundColor: '#000a', justifyContent: 'flex-end' }}>
          <View style={{ backgroundColor: colors.bg2, borderTopLeftRadius: radius.lg, borderTopRightRadius: radius.lg, padding: space.xl }}>
            <Title style={{ marginBottom: space.lg }}>{t('more.language')}</Title>
            {LANGUAGES.map((l) => (
              <TouchableOpacity key={l.code} onPress={() => { setLang(l.code); setLangOpen(false); }} activeOpacity={0.7}
                style={{ flexDirection: 'row', alignItems: 'center', paddingVertical: 14, borderBottomWidth: 1, borderBottomColor: colors.border }}>
                <Text style={{ color: colors.fg, fontSize: 16, flex: 1, fontWeight: l.code === lang ? '800' : '500' }}>{l.label}</Text>
                {l.code === lang ? <Text style={{ color: accent, fontSize: 18 }}>✓</Text> : null}
              </TouchableOpacity>
            ))}
            {LANGUAGES.find((l) => l.code === lang)?.rtl ? (
              <Text style={{ color: colors.fg3, fontSize: 11, marginTop: 12 }}>Right-to-left layout fully applies after an app restart.</Text>
            ) : null}
            <Button title={t('common.done')} variant="ghost" onPress={() => setLangOpen(false)} style={{ marginTop: space.sm }} />
          </View>
        </View>
      </Modal>
    </Screen>
  );
}

function MenuItem({ icon, label, onPress }) {
  const { colors } = useTheme();
  return (
    <TouchableOpacity onPress={onPress} activeOpacity={0.7}
      style={{ flexDirection: 'row', alignItems: 'center', paddingVertical: 16,
        borderBottomWidth: 1, borderBottomColor: colors.border }}>
      <Text style={{ fontSize: 18, width: 30 }}>{icon}</Text>
      <Text style={{ color: colors.fg, fontSize: 15, flex: 1, fontWeight: '600' }}>{label}</Text>
      <Text style={{ color: colors.fg3, fontSize: 18 }}>›</Text>
    </TouchableOpacity>
  );
}

function ChangePasswordModal({ visible, onClose }) {
  const { colors } = useTheme();
  const [cur, setCur] = useState('');
  const [next, setNext] = useState('');
  const [busy, setBusy] = useState(false);
  const [msg, setMsg] = useState('');
  const [error, setError] = useState('');

  async function submit() {
    setError(''); setMsg('');
    if (next.length < 8) { setError('New password must be at least 8 characters'); return; }
    setBusy(true);
    try {
      await api.post('/auth/change-password', { current_password: cur, new_password: next });
      setMsg('Password updated'); setCur(''); setNext('');
      setTimeout(onClose, 800);
    } catch (e) { setError(e.message); } finally { setBusy(false); }
  }

  return (
    <Modal visible={visible} animationType="slide" transparent onRequestClose={onClose}>
      <View style={{ flex: 1, backgroundColor: '#000a', justifyContent: 'flex-end' }}>
        <View style={{ backgroundColor: colors.bg2, borderTopLeftRadius: radius.lg, borderTopRightRadius: radius.lg, padding: space.xl }}>
          <Title style={{ marginBottom: space.lg }}>Change Password</Title>
          <Field label="Current password" secureTextEntry value={cur} onChangeText={setCur} />
          <Field label="New password" secureTextEntry value={next} onChangeText={setNext} />
          {error ? <Text style={{ color: colors.red, marginBottom: 8 }}>{error}</Text> : null}
          {msg ? <Text style={{ color: colors.green, marginBottom: 8 }}>{msg}</Text> : null}
          <Button title="Update Password" loading={busy} onPress={submit} />
          <Button title="Cancel" variant="ghost" onPress={onClose} />
        </View>
      </View>
    </Modal>
  );
}
