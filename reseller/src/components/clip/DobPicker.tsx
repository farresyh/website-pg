"use client";

import { useEffect } from "react";
import { defineLocale, en, Locale as PrimeLocale, useLocale } from "@primereact/core/locale";
import { DatePicker, useDatePickerContext } from "primereact/datepicker";
import { Calendar as CalendarIcon } from "@primeicons/react/calendar";
import { ChevronLeft } from "@primeicons/react/chevron-left";
import { ChevronRight } from "@primeicons/react/chevron-right";
import { INPUT } from "@/components/clip/kit";
import { LOCALES, type Locale } from "@/lib/clip/i18n";

/** Month and weekday names from the browser's own locale data, for PrimeReact's picker. */
function names(locale: Locale) {
  const format = (options: Intl.DateTimeFormatOptions, date: Date) => new Intl.DateTimeFormat(locale, { ...options, timeZone: "UTC" }).format(date);
  const months = (month: "long" | "short") => Array.from({ length: 12 }, (_, m) => format({ month }, new Date(Date.UTC(2024, m, 1))));
  // 2024-09-01 is a Sunday, PrimeReact's day 0.
  const days = (weekday: "long" | "short") => Array.from({ length: 7 }, (_, d) => format({ weekday }, new Date(Date.UTC(2024, 8, 1 + d))));
  return { ...en, monthNames: months("long"), monthNamesShort: months("short"), dayNames: days("long"), dayNamesShort: days("short"), dayNamesMin: days("short"), firstDayOfWeek: 1 };
}
const setPrimeLocale = (name: string) => PrimeLocale["use"](name); // not a React hook, whatever its name
LOCALES.forEach((l) => defineLocale(`clip-${l}`, names(l)));

const CELL =
  "grid h-10 w-full cursor-pointer place-items-center rounded-[4px] text-sm hover:bg-pc-fixed focus-visible:outline-2 focus-visible:outline-pc-cyan data-selected:bg-pc-primary data-selected:font-bold data-selected:text-pc-on-primary data-disabled:pointer-events-none data-disabled:opacity-30";
const NAV = "grid size-10 cursor-pointer place-items-center rounded-[4px] hover:bg-pc-fixed focus-visible:outline-2 focus-visible:outline-pc-cyan";
const TITLE = "cursor-pointer rounded-[4px] px-2 py-1 hover:bg-pc-fixed focus-visible:outline-2 focus-visible:outline-pc-cyan";

/**
 * The field. A birth date is found by its year first: each opening starts on the years, then month,
 * then day. It opens on a click, not on focus: Escape returns the focus here, which reopened it.
 */
function DobInput({ label }: { label: string }) {
  const picker = useDatePickerContext();
  const open = picker?.state.opened;
  useEffect(() => {
    if (open) picker?.switchToYearView({ preventDefault() {} } as React.MouseEvent<HTMLButtonElement>);
    // eslint-disable-next-line react-hooks/exhaustive-deps -- once per opening, not on every picker change
  }, [open]);

  return <DatePicker.Input className={`${INPUT} pr-11`} placeholder="DD/MM/YYYY" aria-label={label} onClick={() => !open && picker?.onTriggerClick()} />;
}

const toIso = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}-${String(d.getDate()).padStart(2, "0")}`;

/** The birth date as YYYY-MM-DD ("" when empty), picked or typed as DD/MM/YYYY. The server checks the age. */
export function DobPicker({ value, onChange, locale, label, invalid }: { value: string; onChange: (value: string) => void; locale: Locale; label: string; invalid: boolean }) {
  // PrimeReact's language is one global; its own LocaleProvider sets it during render, which React warns about.
  useEffect(() => {
    setPrimeLocale(`clip-${locale}`);
    return () => setPrimeLocale("en");
  }, [locale]);

  const primeLang = useLocale().lang;

  const today = new Date();
  const adult = new Date(today.getFullYear() - 18, today.getMonth(), today.getDate());

  return (
    <DatePicker.Root
      // PrimeReact works out the week's offset once, at mount: a new language needs a new picker.
      key={primeLang}
      value={value ? new Date(`${value}T00:00:00`) : null}
      onValueChange={(e: { value?: unknown }) => onChange(e.value instanceof Date ? toIso(e.value) : "")}
      dateFormat="dd/mm/yy"
      showOnFocus={false}
      minDate={new Date(1900, 0, 2)}
      maxDate={adult}
      invalid={invalid || undefined}
      required
      className="relative block"
      pt={{ day: { className: CELL }, month: { className: CELL }, year: { className: CELL } }}
    >
      <DobInput label={label} />
      <DatePicker.Trigger type="button" aria-label={label} className="absolute inset-y-0 right-0 grid w-11 cursor-pointer place-items-center rounded-[6px] focus-visible:outline-2 focus-visible:outline-pc-cyan">
        <CalendarIcon aria-hidden className="size-4" />
      </DatePicker.Trigger>
      <DatePicker.Portal>
        <DatePicker.Positioner sideOffset={6}>
          <DatePicker.Popup className="w-[19rem] rounded-[8px] border-2 border-pc-ink bg-pc-card p-3 font-pc-body text-pc-ink shadow-pc-4">
            <DatePicker.Panel>
              <DatePicker.Calendar>
                <DatePicker.Header className="mb-2 flex items-center justify-between">
                  <DatePicker.Prev type="button" className={NAV}>
                    <ChevronLeft aria-hidden className="size-4" />
                  </DatePicker.Prev>
                  <DatePicker.Title className="flex items-center font-pc-display text-base font-bold">
                    <DatePicker.SelectMonth type="button" className={TITLE} />
                    <DatePicker.SelectYear type="button" className={TITLE} />
                    <DatePicker.Decade />
                  </DatePicker.Title>
                  <DatePicker.Next type="button" className={NAV}>
                    <ChevronRight aria-hidden className="size-4" />
                  </DatePicker.Next>
                </DatePicker.Header>
                <DatePicker.Table className="w-full table-fixed border-collapse text-center">
                  <DatePicker.TableHead className="text-xs text-pc-muted" />
                  <DatePicker.TableBody view="date" />
                  <DatePicker.TableBody view="month" />
                  <DatePicker.TableBody view="year" />
                </DatePicker.Table>
              </DatePicker.Calendar>
            </DatePicker.Panel>
          </DatePicker.Popup>
        </DatePicker.Positioner>
      </DatePicker.Portal>
    </DatePicker.Root>
  );
}
