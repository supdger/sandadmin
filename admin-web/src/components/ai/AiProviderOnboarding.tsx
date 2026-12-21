import { IconSetting } from '@douyinfe/semi-icons';
import { Button, Card, Typography } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';
import { useNavigate } from 'react-router';

import { PATH_SYSTEM_AI_PROVIDERS } from '@/routes/paths';

/** 未配置可用模型供应商时的一致引导；只告诉用户下一步和必填项。 */
export function AiProviderOnboarding() {
  const { t } = useTranslation('ai');
  const navigate = useNavigate();

  return (
    <Card className="border border-[var(--semi-color-warning)] bg-[var(--semi-color-warning-light-default)]">
      <div className="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
        <div className="flex flex-col gap-1">
          <Typography.Title heading={6} style={{ margin: 0 }}>
            {t('providerOnboarding.title')}
          </Typography.Title>
          <Typography.Text type="warning">{t('providerOnboarding.description')}</Typography.Text>
          <Typography.Text size="small" type="tertiary">
            {t('providerOnboarding.required')}
          </Typography.Text>
        </div>
        <Button
          type="primary"
          theme="solid"
          icon={<IconSetting />}
          onClick={() => navigate(PATH_SYSTEM_AI_PROVIDERS)}
        >
          {t('providerOnboarding.action')}
        </Button>
      </div>
    </Card>
  );
}
