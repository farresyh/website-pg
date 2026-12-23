/** Money in sen, as RM with two decimals; a negative amount keeps its minus sign (owed, F3). */
export function rm(sen: number): string {
  const abs = (Math.abs(sen) / 100).toLocaleString("en-MY", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  return sen < 0 ? `−RM${abs}` : `RM${abs}`;
}

/** Whole ringgit without decimals (`RM50`), for rule figures in running text. */
export function rmShort(sen: number): string {
  return sen % 100 === 0 ? `RM${(sen / 100).toLocaleString("en-MY")}` : rm(sen);
}

/** What a clip earns before the campaign's budget: the display twin of `ClipCreditService::worthSen()`; 0 = no limit. */
export function clipWorthSen(views: number, ratePer1kSen: number, minViews: number, maxPerClipSen: number): number {
  if (views < minViews) return 0;
  const sen = Math.floor((views * ratePer1kSen) / 1000);
  return maxPerClipSen > 0 ? Math.min(sen, maxPerClipSen) : sen;
}
