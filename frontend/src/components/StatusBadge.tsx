import type { KeyStatus } from '../types';

const LABELS: Record<KeyStatus, string> = {
  green: 'OK',
  yellow: 'Лимит',
  red: 'Exhausted',
};

export default function StatusBadge({ status }: { status: KeyStatus }) {
  return (
    <span className={`badge badge-${status}`}>
      <span className="dot" />
      {LABELS[status]}
    </span>
  );
}
