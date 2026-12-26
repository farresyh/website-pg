import { savedPhone, type Phone } from "./phone.ts";

/**
 * The contact details a guest let us keep on this device ("Remember contact
 * details"). A convenience only: with storage blocked or unreadable, every
 * function here quietly does nothing.
 */
const STORAGE_KEY = "pg_guest_contact";

export interface GuestContact {
  email: string;
  name: string;
  phone: Phone;
}

export function saveGuestContact({ email, name, phone }: GuestContact): void {
  try {
    localStorage.setItem(STORAGE_KEY, JSON.stringify({ name, email, phone: phone.number, phoneCountry: phone.country }));
  } catch {
    // storage blocked
  }
}

export function forgetGuestContact(): void {
  try {
    localStorage.removeItem(STORAGE_KEY);
  } catch {
    // storage blocked
  }
}

/** Only the parts that were saved and are readable. */
export function readGuestContact(): Partial<GuestContact> {
  try {
    const saved = localStorage.getItem(STORAGE_KEY);
    if (!saved) return {};
    const parsed = JSON.parse(saved);
    const phone = savedPhone(parsed.phone, parsed.phoneCountry);
    return {
      ...(parsed.email && typeof parsed.email === "string" ? { email: parsed.email } : {}),
      ...(parsed.name && typeof parsed.name === "string" ? { name: parsed.name } : {}),
      ...(phone ? { phone } : {}),
    };
  } catch {
    return {};
  }
}
