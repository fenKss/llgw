import type { ReasoningMode } from '../types';
import { REASONING_PRESETS, reasoningPreview } from '../reasoning';

interface Props {
  mode: ReasoningMode | null;
  paramsText: string;
  onModeChange: (mode: ReasoningMode | null) => void;
  onParamsChange: (text: string) => void;
}

/**
 * Выбор «диалекта» отключения reasoning. Настройка провайдера главнее
 * клиентской: конфликтующие поля из запроса клиента вычищаются.
 */
export default function ReasoningFields({ mode, paramsText, onModeChange, onParamsChange }: Props) {
  return (
    <>
      <label className="field grow">
        <span>Отключение reasoning</span>
        <select
          value={mode ?? ''}
          onChange={(event) => {
            const value = event.target.value;
            onModeChange(value === '' ? null : (value as ReasoningMode));
          }}
        >
          <option value="">Не менять (по умолчанию)</option>
          {REASONING_PRESETS.map((preset) => (
            <option key={preset.value} value={preset.value}>
              {preset.label}
            </option>
          ))}
        </select>
        <small className="field-hint">
          Поля reasoning из запроса будут заменены. В запрос уйдёт:{' '}
          <code>{reasoningPreview(mode)}</code>
        </small>
      </label>

      {mode === 'custom' && (
        <label className="field">
          <span>Параметры запроса (JSON-объект)</span>
          <textarea
            rows={5}
            value={paramsText}
            onChange={(event) => onParamsChange(event.target.value)}
            placeholder={'{\n  "reasoning_effort": "none"\n}'}
            spellCheck={false}
          />
          <small className="field-hint">
            Ключи <code>model</code>, <code>messages</code> и <code>stream</code> переопределять
            нельзя.
          </small>
        </label>
      )}
    </>
  );
}
