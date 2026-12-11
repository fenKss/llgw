import type { KeyStatus } from '../types';

const LABELS: Record<KeyStatus, string> = {
  green: 'OK',
  yellow: 'Limit',
  red: 'Exhausted',
};

const TITLES: Record<KeyStatus, string> = {
  green: 'Ключ доступен',
  yellow: 'Лимит почти исчерпан',
  red: 'Ключ исчерпан',
};

export default function StatusBadge({ status }: { status: KeyStatus }) {
  return (
    <span className={`badge badge-${status}`} title={TITLES[status]}>
      <span className="dot" />
      {LABELS[status]}
    </span>
  );
}
