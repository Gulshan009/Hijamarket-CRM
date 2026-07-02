import React, { useMemo } from 'react';
import { View, Text, StyleSheet, Share, Platform, TouchableOpacity } from 'react-native';
import { Feather } from '@expo/vector-icons';
import { Screen, Card, Title, Subtle, Loader, Empty, Badge } from '../../../components/ui';
import { useFetch } from '../../../hooks';
import { radius, space } from '../../../theme';
import { useTheme } from '../../../ThemeContext';

export default function ReferralScreen() {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const { data, loading, refreshing, refetch } = useFetch('/client/referral');
  if (loading) return <Loader />;
  const refs = data?.referrals || [];

  async function share() {
    const url = data?.url;
    if (!url) return;
    if (Platform.OS === 'web') { try { await navigator.clipboard.writeText(url); window.alert('Referral link copied'); } catch {} }
    else Share.share({ message: `Join HijaMarket with my referral link: ${url}` });
  }

  return (
    <Screen refreshing={refreshing} onRefresh={refetch}>
      <Title style={{ marginBottom: space.lg }}>Refer a Friend</Title>
      <Card style={{ backgroundColor: colors.accentDim, borderColor: colors.accent + '55' }}>
        <Subtle>Your referral code</Subtle>
        <Text style={{ color: colors.accent, fontWeight: '900', fontSize: 26, marginTop: 4 }}>{data?.code}</Text>
        <Subtle numberOfLines={1} style={{ marginTop: 6 }}>{data?.url}</Subtle>
        <TouchableOpacity onPress={share} activeOpacity={0.85} style={st.shareBtn}>
          <Feather name="share-2" size={16} color="#04140F" />
          <Text style={{ color: '#04140F', fontWeight: '700' }}>Share your link</Text>
        </TouchableOpacity>
      </Card>

      <Text style={st.section}>Your Referrals ({data?.count || 0})</Text>
      {refs.length === 0 ? <Empty icon="👥" text="No referrals yet — share your link to start earning" /> : refs.map((r, i) => (
        <Card key={i} style={{ marginBottom: space.sm, flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' }}>
          <View>
            <Text style={{ color: colors.fg, fontWeight: '700' }}>{r.name?.trim() || 'New user'}</Text>
            <Subtle>{String(r.created_at).slice(0, 10)}</Subtle>
          </View>
          <Badge label={r.rewarded ? 'rewarded' : (r.status || 'pending')} />
        </Card>
      ))}
    </Screen>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  shareBtn: { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 8, backgroundColor: colors.accent, borderRadius: radius.md, paddingVertical: 13, marginTop: space.md },
  section: { color: colors.fg, fontSize: 16, fontWeight: '800', marginTop: space.xl, marginBottom: space.sm },
});
