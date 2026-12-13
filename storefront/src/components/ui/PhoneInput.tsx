"use client";

import { phoneCountries, type Phone } from "@/lib/phone";

interface PhoneInputProps {
  id: string;
  value: Phone;
  onChange: (value: Phone) => void;
  /** The form's field classes without a width, so both boxes match the fields around them. */
  fieldClassName: string;
  placeholder?: string;
  required?: boolean;
}

/**
 * ADR-116 2026-12-13 addendum: the country a number is read in, then the
 * number. The country is a native `<select>` laid over its flag and dial code,
 * so it keeps the platform's own picker, keyboard search and screen-reader
 * label while showing only "🇲🇾 +60".
 */
export default function PhoneInput({ id, value, onChange, fieldClassName, placeholder, required }: PhoneInputProps) {
  // Built once per page load (cached in `phoneCountries`).
  const countries = phoneCountries();
  const selected = countries.find((c) => c.code === value.country);

  return (
    <div className="flex gap-2">
      <div className={`${fieldClassName} relative flex shrink-0 items-center gap-1.5 focus-within:border-secondary`}>
        <span aria-hidden="true">{selected?.flag}</span>
        <span aria-hidden="true" className="tabular-nums">
          {selected?.dialCode}
        </span>
        <span aria-hidden="true" className="text-[10px] text-on-surface-variant">
          ▼
        </span>
        <select
          aria-label="Phone country"
          value={value.country}
          onChange={(e) => onChange({ ...value, country: e.target.value })}
          className="absolute inset-0 cursor-pointer opacity-0"
        >
          {countries.map((c) => (
            <option key={c.code} value={c.code}>
              {c.flag} {c.name} ({c.dialCode})
            </option>
          ))}
        </select>
      </div>
      <input
        id={id}
        type="tel"
        autoComplete="tel-national"
        value={value.number}
        onChange={(e) => onChange({ ...value, number: e.target.value })}
        placeholder={placeholder}
        className={`${fieldClassName} min-w-0 flex-1`}
        required={required}
      />
    </div>
  );
}
