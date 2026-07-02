import React from 'react';
import { View, Text } from 'react-native';
import { Screen, Card, Title, Subtle, Loader, Badge, Empty, Button } from '../../../components/ui';
import { useFetch } from '../../../hooks';
import { space } from '../../../theme';
import { useTheme } from '../../../ThemeContext';

export default function DocumentsScreen({ navigation }) {
  const { colors } = useTheme();
  const { data, loading, refreshing, refetch } = useFetch('/client/documents');
  if (loading) return <Loader />;
  const docs = data || [];
  return (
    <Screen refreshing={refreshing} onRefresh={refetch}>
      <View style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', marginBottom: space.lg }}>
        <Title>My Documents</Title>
        <Button title="Upload" icon="＋" onPress={() => navigation.navigate('KycUpload')} style={{ height: 40, paddingHorizontal: 16 }} />
      </View>
      {docs.length === 0 ? <Empty icon="📄" text="No documents uploaded yet" /> : docs.map((d) => (
        <Card key={d.id} style={{ marginBottom: space.sm, flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between' }}>
          <View style={{ flex: 1 }}>
            <Text style={{ color: colors.fg, fontWeight: '700', textTransform: 'capitalize' }}>{String(d.doc_type).replace(/_/g, ' ')}</Text>
            <Subtle>{d.original_name} · {String(d.created_at).slice(0, 10)}</Subtle>
            {d.reject_reason ? <Text style={{ color: colors.red, fontSize: 12, marginTop: 2 }}>{d.reject_reason}</Text> : null}
          </View>
          <Badge label={d.status} />
        </Card>
      ))}
    </Screen>
  );
}
