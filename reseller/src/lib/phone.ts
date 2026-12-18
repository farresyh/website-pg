/* GENERATED from storefront/src/lib/phone.ts by scripts/sync-shared-files.mjs. Do not edit. */
import { getCountries, getCountryCallingCode, isPossiblePhoneNumber, type CountryCode } from "libphonenumber-js/min";

/**
 * ADR-116 2026-12-13 addendum: a phone is the number as typed plus the
 * country it is read in. The backend reads it (`PhoneNumber::canonical()`,
 * the same libphonenumber rules); this side only offers the countries and
 * says early whether the number can be one in the country chosen. A typed
 * `+` always wins over the country.
 */
export interface Phone {
  country: string;
  number: string;
}

/** Malaysia's; a region's order form passes its own (`REGIONS[code].phoneCountry`, ADR-154 PR 7b addendum, point 17). */
export const DEFAULT_PHONE_COUNTRY = "MY";

export function emptyPhone(country: string = DEFAULT_PHONE_COUNTRY): Phone {
  return { country, number: "" };
}

export function isPossiblePhone(phone: Phone): boolean {
  return phone.number.trim() !== "" && isPossiblePhoneNumber(phone.number, phone.country as CountryCode);
}

/** The two request fields every phone travels as. */
export function phoneFields(phone: Phone): { customer_phone: string; customer_phone_country: string } {
  return { customer_phone: phone.number, customer_phone_country: phone.country };
}

export interface PhoneCountry {
  code: string;
  name: string;
  dialCode: string;
  flag: string;
}

/** A regional-indicator pair: "MY" → 🇲🇾. */
function flagOf(code: string): string {
  return String.fromCodePoint(...[...code].map((c) => 0x1f1a5 + c.charCodeAt(0)));
}

let cached: PhoneCountry[] | null = null;

/** Every country libphonenumber knows, named by the browser (`Intl.DisplayNames`), A–Z. */
export function phoneCountries(): PhoneCountry[] {
  if (cached) return cached;
  const names = new Intl.DisplayNames(["en"], { type: "region" });
  cached = getCountries()
    .map((code) => ({ code, name: names.of(code) ?? code, dialCode: `+${getCountryCallingCode(code)}`, flag: flagOf(code) }))
    .sort((a, b) => a.name.localeCompare(b.name));
  return cached;
}

/** A saved contact from before the selector has no country: it was typed as Malaysian. */
export function savedPhone(number: unknown, country: unknown): Phone | null {
  if (typeof number !== "string" || number === "") return null;
  const known = typeof country === "string" && phoneCountries().some((c) => c.code === country);
  return { number, country: known ? (country as string) : DEFAULT_PHONE_COUNTRY };
}
