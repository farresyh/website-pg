"use client";

/**
 * ADR-140 decisions 6–7 and the 2026-12-17 addendum: a game's page content in
 * one locale (summary, about, FAQ), with its own Publish and its own save. The
 * backend decides who sees it: the primary brand, in the regions this locale
 * is shown in, once published.
 */

import { useState } from "react";
import { Label } from "@/components/ui/label";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import { Button } from "@/components/ui/button";
import { Switch } from "@/components/ui/switch";
import { ApiError } from "@/lib/api-client";
import { notify } from "@/components/ui/toast";
import { localeName, updateGameContent, type GameContentEntry, type GameContentStatus, type GameFaqItem, type GameSeoDetail } from "@/lib/seo";

const SUMMARY_MAX = 300;
const ABOUT_MAX = 2000;
const FAQ_MAX_ITEMS = 8;
const QUESTION_MAX = 150;
const ANSWER_MAX = 500;

export const CONTENT_STATUS_TAG: Record<GameContentStatus, { severity: "success" | "warn" | "danger"; label: string }> = {
  published: { severity: "success", label: "Published" },
  draft: { severity: "warn", label: "Draft" },
  empty: { severity: "danger", label: "Empty" },
};

interface ContentForm {
  summary: string;
  about: string;
  faq: GameFaqItem[];
  published: boolean;
}

function formOf(entry: GameContentEntry): ContentForm {
  return { summary: entry.summary ?? "", about: entry.about ?? "", faq: entry.faq ?? [], published: entry.status === "published" };
}

export default function GameContentEditor({
  gameId,
  entry,
  onSaved,
}: {
  gameId: number;
  entry: GameContentEntry;
  onSaved: (game: GameSeoDetail) => void;
}) {
  const [content, setContent] = useState<ContentForm>(() => formOf(entry));
  const [saving, setSaving] = useState(false);
  const { locale } = entry;

  async function handleSave() {
    setSaving(true);
    try {
      const updated = await updateGameContent(gameId, locale, {
        summary: content.summary.trim() || null,
        about: content.about.trim() || null,
        // A half-filled row is a mistake the server would refuse; a blank one is just an unused row.
        faq: content.faq.filter((item) => item.question.trim() !== "" || item.answer.trim() !== ""),
        published: content.published,
      });
      const saved = updated.contents.find((c) => c.locale === locale);
      if (saved) setContent(formOf(saved));
      onSaved(updated);
      notify.success(saved?.status === "published" ? `${localeName(locale)} content saved and published` : `${localeName(locale)} content saved as a draft`);
    } catch (err) {
      notify.error("Could not save content", err instanceof ApiError ? err.message : "Action failed.");
    } finally {
      setSaving(false);
    }
  }

  function setFaqItem(index: number, patch: Partial<GameFaqItem>) {
    setContent({ ...content, faq: content.faq.map((item, i) => (i === index ? { ...item, ...patch } : item)) });
  }

  const id = (field: string) => `${locale}_${field}`;

  return (
    <div className="rounded-lg border border-border bg-surface p-5">
      <h2 className="text-sm font-semibold text-ink">Page content · {localeName(locale)}</h2>
      {/* ADR-140 decision 7: primary brand only, and only once published. */}
      <p className="mb-4 mt-1 text-sm text-ink-muted">
        Shown on this game&apos;s page in {entry.regions.join(" and ")} on the main PekanGame storefront only, under the reviews, once published. A
        draft stays hidden. Plain text; a blank line starts a new paragraph.{" "}
        Write in {localeName(locale)}{locale === "ms" ? " and keep gaming terms in English" : ""}.{" "}
        {entry.regions.length > 1 &&
          "One text is shown in every country listed, so name no payment method and no delivery time."}{" "}
        When this is blank or a draft, those pages show no About or FAQ.
      </p>

      <div className="space-y-4">
        <div>
          <Label htmlFor={id("summary")}>Summary ({content.summary.length}/{SUMMARY_MAX})</Label>
          <Textarea id={id("summary")} maxLength={SUMMARY_MAX} rows={3} value={content.summary} onChange={(e) => setContent({ ...content, summary: e.target.value })} />
          <p className="mt-1 text-xs text-ink-muted">One or two sentences. Also the meta description (cut at about 155 characters), the AI summary and the llms.txt line.</p>
        </div>

        <div>
          <Label htmlFor={id("about")}>About ({content.about.length}/{ABOUT_MAX})</Label>
          <Textarea id={id("about")} maxLength={ABOUT_MAX} rows={9} value={content.about} onChange={(e) => setContent({ ...content, about: e.target.value })} />
        </div>

        <div>
          <div className="mb-2 flex items-center justify-between">
            <Label>FAQ ({content.faq.length}/{FAQ_MAX_ITEMS})</Label>
            <Button
              type="button"
              variant="outlined"
              disabled={content.faq.length >= FAQ_MAX_ITEMS}
              onClick={() => setContent({ ...content, faq: [...content.faq, { question: "", answer: "" }] })}
            >
              Add question
            </Button>
          </div>
          {content.faq.length === 0 && <p className="text-sm text-ink-muted">No questions yet.</p>}
          <div className="space-y-3">
            {content.faq.map((item, index) => (
              <div key={index} className="rounded-xl border border-border p-4">
                <Label htmlFor={id(`faq_question_${index}`)}>Question ({item.question.length}/{QUESTION_MAX})</Label>
                <Input id={id(`faq_question_${index}`)} maxLength={QUESTION_MAX} value={item.question} onChange={(e) => setFaqItem(index, { question: e.target.value })} />
                <div className="mt-3">
                  <Label htmlFor={id(`faq_answer_${index}`)}>Answer ({item.answer.length}/{ANSWER_MAX})</Label>
                  <Textarea id={id(`faq_answer_${index}`)} maxLength={ANSWER_MAX} rows={3} value={item.answer} onChange={(e) => setFaqItem(index, { answer: e.target.value })} />
                </div>
                <div className="mt-3 flex justify-end">
                  <Button type="button" variant="outlined" onClick={() => setContent({ ...content, faq: content.faq.filter((_, i) => i !== index) })}>
                    Remove
                  </Button>
                </div>
              </div>
            ))}
          </div>
        </div>

        <div className="flex items-center justify-between border-t border-border pt-4">
          <div>
            <span className="text-sm text-ink">Published</span>
            <p className="text-xs text-ink-muted">Off keeps it a draft. Saving published content changes the sitemap date only when the text changed.</p>
          </div>
          <Switch checked={content.published} onChange={(v) => setContent({ ...content, published: v })} ariaLabel={`Published (${localeName(locale)})`} />
        </div>
      </div>

      <div className="mt-5 flex justify-end">
        <Button type="button" onClick={handleSave} disabled={saving}>
          {saving ? "Saving…" : `Save ${localeName(locale)} content`}
        </Button>
      </div>
    </div>
  );
}
