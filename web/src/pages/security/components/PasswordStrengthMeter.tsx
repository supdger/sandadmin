import { Progress, Typography } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';

import type { PasswordPolicy } from '@/api/v1/security';
import { measurePasswordStrength } from './passwordStrength';

export interface PasswordStrengthMeterProps {
  password: string;
  policy?: PasswordPolicy;
}

/** 密码输入下方的实时强度反馈；缺项文案来自语言包。 */
export function PasswordStrengthMeter({ password, policy }: PasswordStrengthMeterProps) {
  const { t } = useTranslation('security');
  const result = measurePasswordStrength(password, policy);
  const stroke = result.percent >= 80 ? 'var(--semi-color-success)' : result.percent >= 45 ? 'var(--semi-color-warning)' : 'var(--semi-color-danger)';
  const missingText = result.missing.map((key) => t(`password.missing.${key}`)).join(t('password.missingJoin'));

  return (
    <div className="flex flex-col gap-1" aria-live="polite">
      <Progress percent={result.percent} stroke={stroke} showInfo={false} size="small" />
      <Typography.Text size="small" type={result.percent >= 80 ? 'success' : 'secondary'}>
        {result.percent >= 80 ? t('password.strong') : missingText === '' ? t('password.medium') : t('password.weakWithMissing', { missing: missingText })}
      </Typography.Text>
    </div>
  );
}
