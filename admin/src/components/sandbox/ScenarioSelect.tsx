import { Label } from "@/components/ui/label";
import { SimpleSelect } from "@/components/ui/select";
import { SANDBOX_SCENARIOS, type SandboxScenario } from "@/lib/sandboxOrders";

interface Props {
  id: string;
  options: typeof SANDBOX_SCENARIOS;
  value: SandboxScenario;
  onChange: (value: SandboxScenario) => void;
}

/** What the simulated supplier will do, with the chosen one explained under it. */
export default function ScenarioSelect({ id, options, value, onChange }: Props) {
  return (
    <div>
      <Label htmlFor={id}>What should happen</Label>
      <SimpleSelect id={id} value={value} onChange={(v) => onChange(v as SandboxScenario)} options={options} />
      <p className="mt-1.5 text-theme-xs text-ink-muted">{options.find((s) => s.value === value)?.hint}</p>
    </div>
  );
}
