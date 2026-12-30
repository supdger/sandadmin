import { Card, Typography } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';

export default function HelloWorkbenchCard() {
  const { t } = useTranslation('plugin-sand-hello');

  return (
    <Card title={t('workbench.title')}>
      <Typography.Text>{t('workbench.desc')}</Typography.Text>
    </Card>
  );
}
