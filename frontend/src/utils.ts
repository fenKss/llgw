export function formatDate(value: string | null): string {
  if (!value) {
    return '—';
  }

  const date = new Date(value);
  if (Number.isNaN(date.getTime())) {
    return '—';
  }

  return date.toLocaleString('ru-RU', {
    day: '2-digit',
    month: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
  });
}

export function timeLeft(value: string | null): string {
  if (!value) {
    return '—';
  }

  const diff = new Date(value).getTime() - Date.now();
  if (Number.isNaN(diff) || diff <= 0) {
    return 'истёк';
  }

  const seconds = Math.floor(diff / 1000);
  const minutes = Math.floor(seconds / 60);
  const rest = seconds % 60;

  if (minutes > 0) {
    return `${minutes}м ${rest}с`;
  }

  return `${rest}с`;
}

export function remainingLabel(value: number): string {
  if (value < 0) {
    return 'н/д';
  }

  return String(value);
}
