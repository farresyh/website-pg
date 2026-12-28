import Link from "next/link";
import { CardHead, Panel } from "@/components/composites";

/**
 * ADR-133 decision 16, updated by ADR-161: try the API with a test key
 * first, then keep the first real order small.
 */
export default function FirstOrderCard() {
  return (
    <Panel>
      <CardHead title="Your first order" description="Live orders are real and are paid from your Purchase Balance." />
      <ul className="space-y-2 border-t border-border px-5 py-4 text-sm text-ink-muted">
        <li>
          <strong className="text-ink">Using the API?</strong> Try it with a{" "}
          <Link href="/api-keys?mode=test" className="font-semibold text-cyan-ink hover:underline">
            test key
          </Link>{" "}
          first. Nothing is charged.
        </li>
        <li>
          <strong className="text-ink">Start small.</strong> Pick a low-priced package for your first live order.
        </li>
        <li>
          <strong className="text-ink">Check the player ID first.</strong> New order checks it for many games and shows the player name. The API does not check an ID before you order.
        </li>
        <li>
          <strong className="text-ink">If an order fails,</strong> its amount returns to your Purchase Balance.
        </li>
      </ul>
    </Panel>
  );
}
