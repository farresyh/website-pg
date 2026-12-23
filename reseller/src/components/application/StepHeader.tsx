/**
 * ADR-133 2026-12-23 addendum (founder): the self-serve sign-up is one step per screen, with
 * where the applicant is shown on top: "Step 2 of 4: Your details" and four bars.
 */
export const SIGNUP_STEPS = ["Create your account", "Your details", "Documents", "Choose a tier and pay"] as const;

export default function StepHeader({ step }: { step: 1 | 2 | 3 | 4 }) {
  return (
    <div>
      <p className="text-sm text-ink-muted">
        <b className="font-semibold text-ink">
          Step {step} of {SIGNUP_STEPS.length}
        </b>
        : {SIGNUP_STEPS[step - 1]}
      </p>
      <ol className="mt-2.5 grid grid-cols-4 gap-2" aria-label={`Step ${step} of ${SIGNUP_STEPS.length}`}>
        {SIGNUP_STEPS.map((label, i) => (
          <li key={label} className={`h-1 rounded-full ${i < step ? "bg-cyan-600" : "bg-border"}`}>
            <span className="sr-only">
              {label}
              {i + 1 < step ? " (done)" : i + 1 === step ? " (current)" : ""}
            </span>
          </li>
        ))}
      </ol>
    </div>
  );
}
