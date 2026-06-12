import React, { useState } from 'react';
import { View, Text, TouchableOpacity, StyleSheet, Image, Platform, Alert } from 'react-native';
import { Feather } from '@expo/vector-icons';
import * as ImagePicker from 'expo-image-picker';
import { Screen, Card, Title, Subtle, Button } from '../../../components/ui';
import { api } from '../../../api';
import { track } from '../../../analytics';
import { colors, radius, space } from '../../../theme';

const DOC_TYPES = [
  { key: 'identity', label: 'ID / Passport', icon: 'credit-card' },
  { key: 'proof_of_address', label: 'Proof of Address', icon: 'home' },
  { key: 'selfie', label: 'Selfie with ID', icon: 'user' },
];

export default function KycUploadScreen({ navigation }) {
  const [docType, setDocType] = useState('identity');
  const [asset, setAsset] = useState(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  async function pick() {
    setError('');
    const perm = await ImagePicker.requestMediaLibraryPermissionsAsync();
    if (!perm.granted) { setError('Photo permission is required'); return; }
    const res = await ImagePicker.launchImageLibraryAsync({
      mediaTypes: ImagePicker.MediaTypeOptions.Images,
      base64: true, quality: 0.7,
    });
    if (!res.canceled && res.assets?.[0]?.base64) setAsset(res.assets[0]);
  }

  async function upload() {
    if (!asset) { setError('Choose a document image first'); return; }
    setError(''); setBusy(true);
    try {
      const name = asset.fileName || `kyc.${(asset.uri || '').split('.').pop() || 'jpg'}`;
      await api.post('/client/kyc', { doc_type: docType, filename: name, content_base64: asset.base64 });
      track('kyc_upload', { doc_type: docType });
      const msg = 'Document uploaded — our team will review it shortly.';
      Platform.OS === 'web' ? window.alert(msg) : Alert.alert('Uploaded', msg);
      navigation.goBack();
    } catch (e) {
      setError(e.message || 'Upload failed');
    } finally { setBusy(false); }
  }

  return (
    <Screen>
      <Title style={{ marginBottom: 4 }}>Upload Document</Title>
      <Subtle style={{ marginBottom: space.lg }}>Verify your identity to unlock full features.</Subtle>

      <Subtle>Document type</Subtle>
      <View style={{ gap: 8, marginTop: 8, marginBottom: space.lg }}>
        {DOC_TYPES.map((d) => {
          const on = d.key === docType;
          return (
            <TouchableOpacity key={d.key} activeOpacity={0.85} onPress={() => setDocType(d.key)}
              style={[st.type, { borderColor: on ? colors.primary : colors.border, backgroundColor: on ? colors.primaryDim : '#fff' }]}>
              <Feather name={d.icon} size={18} color={on ? colors.primary : colors.fg2} style={{ width: 28 }} />
              <Text style={{ color: colors.fg, fontWeight: '600', flex: 1 }}>{d.label}</Text>
              {on ? <Feather name="check" size={18} color={colors.primary} /> : null}
            </TouchableOpacity>
          );
        })}
      </View>

      <TouchableOpacity activeOpacity={0.85} onPress={pick}>
        <Card style={st.dropzone}>
          {asset?.uri ? (
            <Image source={{ uri: asset.uri }} style={st.preview} resizeMode="cover" />
          ) : (
            <>
              <Feather name="upload-cloud" size={34} color={colors.fg3} />
              <Text style={{ color: colors.fg, fontWeight: '700', marginTop: 10 }}>Choose an image</Text>
              <Subtle>JPG or PNG, up to 8 MB</Subtle>
            </>
          )}
        </Card>
      </TouchableOpacity>

      {error ? <Text style={{ color: colors.red, marginTop: space.md, textAlign: 'center' }}>{error}</Text> : null}
      <Button title="Submit for Review" loading={busy} onPress={upload} style={{ marginTop: space.lg }} disabled={!asset} />
    </Screen>
  );
}

const st = StyleSheet.create({
  type: { flexDirection: 'row', alignItems: 'center', padding: 14, borderRadius: radius.md, borderWidth: 1 },
  dropzone: { alignItems: 'center', justifyContent: 'center', paddingVertical: space.xxl, borderStyle: 'dashed' },
  preview: { width: '100%', height: 200, borderRadius: radius.sm },
});
