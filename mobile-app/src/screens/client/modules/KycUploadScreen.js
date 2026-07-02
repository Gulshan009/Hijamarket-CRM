import React, { useState, useMemo } from 'react';
import { View, Text, TouchableOpacity, StyleSheet, Image, Platform, Alert } from 'react-native';
import { Feather } from '@expo/vector-icons';
import * as ImagePicker from 'expo-image-picker';
import { Screen, Card, Title, Subtle, Button, Loader } from '../../../components/ui';
import { NavyIcon } from '../../../components/celestial';
import { useFetch, invalidate } from '../../../hooks';
import { api } from '../../../api';
import { track } from '../../../analytics';
import { radius, space, statusColor } from '../../../theme';
import { useTheme } from '../../../ThemeContext';

const STEPS = [
  { key: 'identity', label: 'ID / Passport', icon: 'credit-card', hint: 'A clear photo of your government-issued ID, driving licence or passport.' },
  { key: 'proof_of_address', label: 'Proof of Address', icon: 'home', hint: 'A recent utility bill or bank statement (last 3 months) showing your name and address.' },
  { key: 'selfie', label: 'Selfie with ID', icon: 'user', hint: 'A selfie of you holding the ID document used above, face and details clearly visible.' },
];

export default function KycUploadScreen({ navigation }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const docs = useFetch('/client/documents');
  const [open, setOpen] = useState(null);

  if (docs.loading) return <Loader text="Loading verification status…" />;

  const latest = {};
  for (const d of (docs.data || [])) {
    if (!latest[d.doc_type] || d.id > latest[d.doc_type].id) latest[d.doc_type] = d;
  }
  const approvedCount = STEPS.filter((s) => latest[s.key]?.status === 'approved').length;
  const allApproved = approvedCount === STEPS.length;

  return (
    <Screen refreshing={docs.refreshing} onRefresh={docs.refetch}>
      <Title style={{ marginBottom: 4 }}>Verify Your Identity</Title>
      <Subtle style={{ marginBottom: space.lg }}>Complete all 3 steps to unlock deposits, withdrawals and full trading features.</Subtle>

      <Card style={{ marginBottom: space.lg }}>
        <View style={{ flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', marginBottom: space.sm }}>
          <Text style={st.progressTxt}>{allApproved ? 'Verification complete' : `${approvedCount} of ${STEPS.length} steps verified`}</Text>
          {allApproved ? <Feather name="check-circle" size={18} color={colors.green} /> : null}
        </View>
        <View style={st.progressTrack}>
          <View style={[st.progressFill, { width: `${(approvedCount / STEPS.length) * 100}%`, backgroundColor: allApproved ? colors.green : colors.primary }]} />
        </View>
      </Card>

      {STEPS.map((step, i) => (
        <KycStep key={step.key} step={step} index={i} doc={latest[step.key]}
          open={open === step.key} onToggle={() => setOpen(open === step.key ? null : step.key)}
          onUploaded={() => { setOpen(null); invalidate('/client/documents'); docs.refetch(); }} />
      ))}
    </Screen>
  );
}

function KycStep({ step, index, doc, open, onToggle, onUploaded }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const status = doc?.status || 'none';
  const tone = status === 'none' ? colors.fg3 : statusColor(status);
  const label = status === 'none' ? 'Not submitted' : status === 'pending' ? 'In review' : status;

  return (
    <Card style={{ marginBottom: space.sm }} noBlur>
      <TouchableOpacity activeOpacity={0.7} onPress={onToggle} style={st.head}>
        <NavyIcon name={step.icon} tile={44} size={20} bg={status === 'approved' ? colors.green : status === 'rejected' ? colors.red : colors.cardAlt} />
        <View style={{ flex: 1, marginLeft: 12 }}>
          <Text style={st.stepLabel}>{index + 1}. {step.label}</Text>
          <Text style={[st.stepStatus, { color: tone }]}>{label}</Text>
        </View>
        <Feather name={open ? 'chevron-up' : 'chevron-down'} size={18} color={colors.fg3} />
      </TouchableOpacity>

      {status === 'rejected' && doc?.reject_reason ? (
        <View style={st.rejectBox}>
          <Feather name="alert-triangle" size={14} color={colors.red} />
          <Text style={st.rejectTxt}>{doc.reject_reason}</Text>
        </View>
      ) : null}

      {open ? <StepUpload step={step} canSubmit={status !== 'approved'} onUploaded={onUploaded} /> : null}
    </Card>
  );
}

function StepUpload({ step, canSubmit, onUploaded }) {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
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
      await api.post('/client/kyc', { doc_type: step.key, filename: name, content_base64: asset.base64 });
      track('kyc_upload', { doc_type: step.key });
      const msg = 'Document uploaded — our team will review it shortly.';
      Platform.OS === 'web' ? window.alert(msg) : Alert.alert('Uploaded', msg);
      setAsset(null);
      onUploaded();
    } catch (e) {
      setError(e.message || 'Upload failed');
    } finally { setBusy(false); }
  }

  return (
    <View style={st.uploadWrap}>
      <Subtle style={{ marginBottom: space.sm }}>{step.hint}</Subtle>
      {canSubmit ? (
        <>
          <TouchableOpacity activeOpacity={0.85} onPress={pick} style={st.dropzone}>
            {asset?.uri ? (
              <Image source={{ uri: asset.uri }} style={st.preview} resizeMode="cover" />
            ) : (
              <>
                <Feather name="upload-cloud" size={30} color={colors.fg3} />
                <Text style={{ color: colors.fg, fontWeight: '700', marginTop: 8 }}>Choose an image</Text>
                <Subtle>JPG or PNG, up to 8 MB</Subtle>
              </>
            )}
          </TouchableOpacity>
          {error ? <Text style={{ color: colors.red, marginTop: space.sm, textAlign: 'center' }}>{error}</Text> : null}
          <Button title="Submit for Review" loading={busy} onPress={upload} style={{ marginTop: space.md }} disabled={!asset} />
        </>
      ) : (
        <View style={st.doneBox}>
          <Feather name="check-circle" size={18} color={colors.green} />
          <Text style={st.doneTxt}>This document has been verified.</Text>
        </View>
      )}
    </View>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  progressTxt: { color: colors.fg, fontWeight: '700', fontSize: 14 },
  progressTrack: { height: 8, borderRadius: 4, backgroundColor: colors.cardAlt, overflow: 'hidden' },
  progressFill: { height: '100%', borderRadius: 4 },
  head: { flexDirection: 'row', alignItems: 'center' },
  stepLabel: { color: colors.fg, fontWeight: '700', fontSize: 15 },
  stepStatus: { fontSize: 12, fontWeight: '700', marginTop: 2, textTransform: 'capitalize' },
  rejectBox: { flexDirection: 'row', alignItems: 'flex-start', gap: 8, backgroundColor: colors.redDim, borderRadius: radius.sm, padding: space.sm, marginTop: space.sm },
  rejectTxt: { color: colors.red, fontSize: 12, flex: 1, lineHeight: 17 },
  uploadWrap: { marginTop: space.md, paddingTop: space.md, borderTopWidth: 1, borderTopColor: colors.border },
  dropzone: { alignItems: 'center', justifyContent: 'center', paddingVertical: space.xl, borderWidth: 1, borderStyle: 'dashed', borderColor: colors.borderIn, borderRadius: radius.md },
  preview: { width: '100%', height: 180, borderRadius: radius.sm },
  doneBox: { flexDirection: 'row', alignItems: 'center', gap: 8, backgroundColor: colors.greenDim, borderRadius: radius.sm, padding: space.sm },
  doneTxt: { color: colors.green, fontSize: 13, fontWeight: '600' },
});
