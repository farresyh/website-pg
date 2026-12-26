import { apiFetch } from "@/lib/api-client";

/** ADR-136 decision 33: the CS Assistant's settings. Mirrors `Admin\CsAssistantSettingsController`. */

export type Mode = "off" | "shadow" | "live";

export interface AssistantSettings {
  mode: Mode;
  /** In Live, these go to staff instead of being answered. */
  categories_off: string[];
  answer_model: string;
  reassure_minutes: number;
  handover_minutes: number;
  manual_handover_minutes: number;
  burst_wait_seconds: number;
  takeover_hours: number;
  /** Malaysia time, "HH:MM"; closing may be after midnight. */
  staff_opens_at: string;
  staff_closes_at: string;
  handover_remind_minutes: number;
  handover_give_up_hours: number;
  handover_text_open: string;
  handover_text_closed: string;
  picture_text: string;
  daily_cost_cap_sen: number;
  cost_cap_tripped_at?: string | null;
  /** Since when it cannot answer; null when its last answer worked. */
  failing_since?: string | null;
  updated_at?: string | null;
}

export interface SettingsResponse {
  data: AssistantSettings;
  models: string[];
  missing_keys: string[];
  spent_today_sen: number;
}

const URL = "/api/cs-knowledge/assistant-settings";

export const getSettings = () => apiFetch<SettingsResponse>(URL);
export const saveSettings = (s: AssistantSettings) => apiFetch<SettingsResponse>(URL, { method: "PUT", body: s });
