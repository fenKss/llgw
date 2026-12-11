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
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
  });
}

/** Короткая дата для плотных списков: «23 ноя, 09:36». */
export function formatShortDate(value: string | null): string {
  if (!value) {
    return '—';
  }

  const date = new Date(value);
  if (Number.isNaN(date.getTime())) {
    return '—';
  }

  return date.toLocaleString('ru-RU', {
    day: '2-digit',
    month: 'short',
    hour: '2-digit',
    minute: '2-digit',
  });
}

/** Относительное время: «5 мин назад», «вчера», «23 ноя». */
export function formatRelative(value: string | null): string {
  if (!value) {
    return '—';
  }

  const date = new Date(value);
  const diff = Date.now() - date.getTime();
  if (Number.isNaN(diff)) {
    return '—';
  }

  if (diff < 0) {
    return formatShortDate(value);
  }

  const seconds = Math.floor(diff / 1000);
  if (seconds < 45) {
    return 'только что';
  }

  const minutes = Math.floor(seconds / 60);
  if (minutes < 60) {
    return `${minutes} мин назад`;
  }

  const hours = Math.floor(minutes / 60);
  if (hours < 24) {
    return `${hours} ч назад`;
  }

  const days = Math.floor(hours / 24);
  if (days === 1) {
    return 'вчера';
  }
  if (days < 7) {
    return `${days} дн назад`;
  }

  return formatShortDate(value);
}

/** Сколько осталось до сброса лимита. */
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
  if (minutes < 1) {
    return `${seconds} с`;
  }

  if (minutes < 60) {
    return `${minutes} мин`;
  }

  const hours = Math.floor(minutes / 60);
  if (hours < 24) {
    return `${hours} ч`;
  }

  return `${Math.floor(hours / 24)} дн`;
}

export function remainingLabel(value: number): string {
  if (value < 0) {
    return '—';
  }

  return new Intl.NumberFormat('ru-RU').format(value);
}

/** Русская плюрализация: plural(3, ['модель', 'модели', 'моделей']). */
export function plural(count: number, forms: [string, string, string]): string {
  const abs = Math.abs(count) % 100;
  const last = abs % 10;

  if (abs > 10 && abs < 20) {
    return forms[2];
  }
  if (last > 1 && last < 5) {
    return forms[1];
  }
  if (last === 1) {
    return forms[0];
  }

  return forms[2];
}

export function msLabel(value: number): string {
  if (value < 1000) {
    return `${value} мс`;
  }

  return `${(value / 1000).toFixed(1)} с`;
}
