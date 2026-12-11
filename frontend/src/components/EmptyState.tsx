import type { ReactNode } from 'react';
import Icon from './Icon';
import type { IconName } from './Icon';

interface Props {
  icon?: IconName;
  title: string;
  description?: ReactNode;
  action?: ReactNode;
}

export default function EmptyState({ icon = 'inbox', title, description, action }: Props) {
  return (
    <div className="empty-state">
      <div className="empty-state-icon">
        <Icon name={icon} size={20} />
      </div>
      <div className="empty-state-title">{title}</div>
      {description && <div className="empty-state-text">{description}</div>}
      {action && <div className="empty-state-action">{action}</div>}
    </div>
  );
}
