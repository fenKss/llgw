import type { SVGProps } from 'react';

export type IconName =
  | 'dashboard'
  | 'chat'
  | 'provider'
  | 'plus'
  | 'refresh'
  | 'trash'
  | 'edit'
  | 'chevron-right'
  | 'chevron-down'
  | 'search'
  | 'key'
  | 'x'
  | 'check'
  | 'alert'
  | 'copy'
  | 'stop'
  | 'send'
  | 'settings'
  | 'spark'
  | 'external'
  | 'clock'
  | 'arrow-left'
  | 'server'
  | 'layers'
  | 'menu'
  | 'dots'
  | 'shield'
  | 'bolt'
  | 'eye'
  | 'eye-off'
  | 'inbox';

const PATHS: Record<IconName, string> = {
  dashboard:
    'M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4zM14 14h6v6h-6z',
  chat: 'M21 11.5a8.4 8.4 0 0 1-8.5 8.3 9.3 9.3 0 0 1-3.1-.5L4 21l1.7-4.6a8 8 0 0 1-1.2-4.3A8.4 8.4 0 0 1 13 3.8a8.4 8.4 0 0 1 8 7.7z',
  provider:
    'M3 6.5h18M3 12h18M3 17.5h18M7 6.5v11M17 6.5v11',
  plus: 'M12 5v14M5 12h14',
  refresh:
    'M20 11a8 8 0 1 0-.6 4M20 5v6h-6',
  trash:
    'M4 7h16M9 7V4h6v3M7 7l1 13h8l1-13M10 11v6M14 11v6',
  edit: 'M4 20h4L19 9l-4-4L4 16v4zM14 6l4 4',
  'chevron-right': 'M9 6l6 6-6 6',
  'chevron-down': 'M6 9l6 6 6-6',
  search: 'M11 19a8 8 0 1 0 0-16 8 8 0 0 0 0 16zM21 21l-4.3-4.3',
  key:
    'M14 7a4 4 0 1 1-3.5 5.9L4 19.4V22h3.6l1.3-1.3 1.3 1.3 1.4-1.4-1.2-1.2 1.6-1.6A4 4 0 0 1 14 7zM15.5 8.5h.01',
  x: 'M6 6l12 12M18 6L6 18',
  check: 'M4 12.5l5 5L20 6.5',
  alert: 'M12 3l9.5 17h-19L12 3zM12 9v5M12 17.5h.01',
  copy:
    'M9 9h10v12H9zM5 15H3V3h12v2',
  stop: 'M6 6h12v12H6z',
  send: 'M22 2L11 13M22 2l-7 20-4-9-9-4 20-7z',
  settings:
    'M12 15.5a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7zM19.4 15a1.7 1.7 0 0 0 .3 1.9l.1.1a2 2 0 1 1-2.8 2.8l-.1-.1a1.7 1.7 0 0 0-1.9-.3 1.7 1.7 0 0 0-1 1.5V21a2 2 0 1 1-4 0v-.1a1.7 1.7 0 0 0-1.1-1.5 1.7 1.7 0 0 0-1.9.3l-.1.1a2 2 0 1 1-2.8-2.8l.1-.1a1.7 1.7 0 0 0 .3-1.9 1.7 1.7 0 0 0-1.5-1H3a2 2 0 1 1 0-4h.1a1.7 1.7 0 0 0 1.5-1.1 1.7 1.7 0 0 0-.3-1.9l-.1-.1a2 2 0 1 1 2.8-2.8l.1.1a1.7 1.7 0 0 0 1.9.3H9a1.7 1.7 0 0 0 1-1.5V3a2 2 0 1 1 4 0v.1a1.7 1.7 0 0 0 1 1.5 1.7 1.7 0 0 0 1.9-.3l.1-.1a2 2 0 1 1 2.8 2.8l-.1.1a1.7 1.7 0 0 0-.3 1.9V9a1.7 1.7 0 0 0 1.5 1H21a2 2 0 1 1 0 4h-.1a1.7 1.7 0 0 0-1.5 1z',
  spark: 'M12 3l1.9 5.1L19 10l-5.1 1.9L12 17l-1.9-5.1L5 10l5.1-1.9L12 3z',
  external: 'M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5',
  clock: 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18zM12 7v5l3 2',
  'arrow-left': 'M19 12H5M11 18l-6-6 6-6',
  server:
    'M4 4h16v6H4zM4 14h16v6H4zM7 7h.01M7 17h.01',
  layers: 'M12 3l9 5-9 5-9-5 9-5zM3 12l9 5 9-5M3 16l9 5 9-5',
  menu: 'M4 6h16M4 12h16M4 18h16',
  dots: 'M6 12h.01M12 12h.01M18 12h.01',
  shield: 'M12 3l8 3v6c0 4.5-3.2 7.8-8 9-4.8-1.2-8-4.5-8-9V6l8-3zM9 12l2 2 4-4',
  bolt: 'M13 2L4 14h6l-1 8 9-12h-6l1-8z',
  eye: 'M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7zM12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6z',
  'eye-off':
    'M3 3l18 18M10.6 10.6A3 3 0 0 0 12 15a3 3 0 0 0 2.4-1.2M6.7 6.7C3.9 8.4 2 12 2 12s3.5 7 10 7c1.8 0 3.4-.5 4.8-1.3M9.9 5.2A11 11 0 0 1 12 5c6.5 0 10 7 10 7a18 18 0 0 1-2.2 3.2',
  inbox:
    'M4 13h4l2 3h4l2-3h4M5 5h14l2 8v5a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1v-5l2-8z',
};

interface IconProps extends SVGProps<SVGSVGElement> {
  name: IconName;
  size?: number;
}

export default function Icon({ name, size = 16, className, ...rest }: IconProps) {
  return (
    <svg
      width={size}
      height={size}
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth={1.8}
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden="true"
      focusable="false"
      className={className}
      {...rest}
    >
      <path d={PATHS[name]} />
    </svg>
  );
}
