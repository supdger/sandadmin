import { useState } from 'react';

import { Input, Modal } from '@douyinfe/semi-ui';
import { useTranslation } from 'react-i18next';

export interface RenameConversationModalProps {
  visible: boolean;
  initialTitle: string;
  saving: boolean;
  onCancel: () => void;
  onSave: (title: string) => void;
}

export function RenameConversationModal({ visible, initialTitle, saving, onCancel, onSave }: RenameConversationModalProps) {
  const { t } = useTranslation('ai');
  const [title, setTitle] = useState(initialTitle);

  return (
    <Modal
      title={t('renameTitle')}
      visible={visible}
      confirmLoading={saving}
      okText={t('save')}
      cancelText={t('cancel')}
      okButtonProps={{ disabled: !title.trim() }}
      onCancel={onCancel}
      onOk={() => onSave(title.trim())}
    >
      <Input value={title} onChange={setTitle} placeholder={t('renamePlaceholder')} maxLength={120} showClear autoFocus />
    </Modal>
  );
}
