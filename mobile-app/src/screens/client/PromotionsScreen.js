import React, { useMemo } from 'react';
import { View, Text, ScrollView, TouchableOpacity, StyleSheet, RefreshControl, Image, Linking } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { Feather } from '@expo/vector-icons';
import { Loader, Empty, ErrorState } from '../../components/ui';
import { useFetch } from '../../hooks';
import { radius, space } from '../../theme';
import { useTheme } from '../../ThemeContext';

/** Promotions / offers, sourced from the CRM banners the admin publishes. */
export default function PromotionsScreen() {
  const { colors } = useTheme();
  const st = useMemo(() => makeStyles(colors), [colors]);
  const { data, loading, error, refreshing, refetch } = useFetch('/client/promotions');
  const list = data || [];

  if (loading) return <Loader text="Loading offers…" />;
  if (error) return <ErrorState message={error} onRetry={refetch} />;

  return (
    <SafeAreaView style={st.screen} edges={['left', 'right']}>
      <ScrollView
        contentContainerStyle={{ padding: space.lg, paddingBottom: 40 }}
        refreshControl={<RefreshControl refreshing={refreshing} onRefresh={refetch} tintColor={colors.accent} />}
      >
        {list.length === 0 ? (
          <View style={st.emptyCard}><Empty icon="🎁" text="No active promotions right now" /></View>
        ) : list.map((p, i) => {
          const open = () => p.link_url && Linking.openURL(p.link_url);
          return (
            <TouchableOpacity key={i} activeOpacity={p.link_url ? 0.85 : 1} onPress={open} style={st.card}>
              {p.image_url ? (
                <Image source={{ uri: p.image_url }} style={st.banner} resizeMode="cover" />
              ) : (
                <View style={[st.banner, st.bannerFallback]}><Feather name="gift" size={30} color={colors.accent} /></View>
              )}
              {p.title ? (
                <View style={st.body}>
                  <Text style={st.title}>{p.title}</Text>
                  {p.link_url ? (
                    <View style={st.cta}><Text style={st.ctaTxt}>Learn more</Text><Feather name="arrow-right" size={14} color={colors.accent} /></View>
                  ) : null}
                </View>
              ) : null}
            </TouchableOpacity>
          );
        })}
      </ScrollView>
    </SafeAreaView>
  );
}

const makeStyles = (colors) => StyleSheet.create({
  screen: { flex: 1, backgroundColor: colors.bg },
  emptyCard: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, borderStyle: 'dashed' },
  card: { backgroundColor: colors.cardSolid, borderRadius: radius.md, borderWidth: 1, borderColor: colors.border, overflow: 'hidden', marginBottom: space.md },
  banner: { width: '100%', height: 150, backgroundColor: colors.cardAlt },
  bannerFallback: { alignItems: 'center', justifyContent: 'center' },
  body: { padding: space.lg },
  title: { color: colors.fg, fontSize: 16, fontWeight: '800' },
  cta: { flexDirection: 'row', alignItems: 'center', gap: 6, marginTop: 8 },
  ctaTxt: { color: colors.accent, fontWeight: '700', fontSize: 13 },
});
