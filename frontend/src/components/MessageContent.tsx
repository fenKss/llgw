import { Fragment } from 'react';

/** Минимальный рендер: fenced code blocks + inline code, без внешних зависимостей. */
export default function MessageContent({ content }: { content: string }) {
  const parts = content.split('```');

  return (
    <>
      {parts.map((part, index) => {
        if (index % 2 === 1) {
          const body = part.replace(/^[a-zA-Z0-9_-]*\n/, '');

          return (
            <pre className="code-block" key={index}>
              <code>{body.replace(/\n$/, '')}</code>
            </pre>
          );
        }

        return <TextPart text={part} key={index} />;
      })}
    </>
  );
}

function TextPart({ text }: { text: string }) {
  const segments = text.split(/(`[^`\n]+`)/g);

  return (
    <span className="msg-text">
      {segments.map((segment, index) => {
        if (segment.startsWith('`') && segment.endsWith('`') && segment.length > 2) {
          return (
            <code className="inline-code" key={index}>
              {segment.slice(1, -1)}
            </code>
          );
        }

        return <Fragment key={index}>{segment}</Fragment>;
      })}
    </span>
  );
}
