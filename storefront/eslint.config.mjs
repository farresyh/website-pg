import { defineConfig, globalIgnores } from "eslint/config";
import nextVitals from "eslint-config-next/core-web-vitals";
import nextTs from "eslint-config-next/typescript";

const eslintConfig = defineConfig([
  ...nextVitals,
  ...nextTs,
  {
    rules: {
      // With no `sizes`, the browser assumes the image fills the screen: a
      // 280px card downloaded a 1920px file (ADR-078 2026-11-08 addendum).
      "no-restricted-syntax": [
        "error",
        {
          selector:
            "JSXOpeningElement[name.name='Image']:has(JSXAttribute[name.name='fill']):not(:has(JSXAttribute[name.name='sizes']))",
          message: "A fill Image needs sizes, or the browser downloads a screen-wide file.",
        },
        // ADR-154 decision 25: money is shown only through formatMoney() (src/lib/money.ts).
        ...[
          "Literal[value=/\\bRM(\\d|$)/]",
          "TemplateElement[value.raw=/\\bRM(\\d|$)/]",
          "JSXText[value=/\\bRM\\s*(\\d|$)/]",
        ].map((selector) => ({ selector, message: "Show money with formatMoney() from @/lib/money, not an \"RM\" literal (ADR-154 decision 25)." })),
        // ADR-154 PR 7b addendum, point 6: a full load to an internal path keeps its region too.
        {
          selector: "CallExpression[callee.property.name=/^(assign|replace)$/][callee.object.property.name='location'] > :matches(Literal[value=/^\\//], TemplateLiteral[quasis.0.value.raw=/^\\//])",
          message: "Wrap an internal path in useRegionHref() from @/components/RegionLink (ADR-154 PR 7b).",
        },
      ],
    },
  },
  // ADR-154 2026-12-16 PR 7b addendum, point 6: every internal link and route
  // keeps its region through the one seam, src/components/RegionLink.tsx.
  {
    rules: {
      "no-restricted-imports": [
        "error",
        {
          paths: [
            { name: "next/link", message: "Use RegionLink from @/components/RegionLink: a link keeps its region (ADR-154 PR 7b)." },
            {
              name: "next/navigation",
              importNames: ["useRouter", "usePathname"],
              message: "Use useRegionRouter() / useRegionPathname() from @/components/RegionLink (ADR-154 PR 7b).",
            },
          ],
        },
      ],
    },
  },
  // The seam itself; tracking reports the real URL, prefix included.
  { files: ["src/components/RegionLink.tsx", "src/components/Tracking.tsx"], rules: { "no-restricted-imports": "off" } },
  // A test asserts the text a customer sees, "RM" included.
  { files: ["**/*.test.ts"], rules: { "no-restricted-syntax": "off" } },
  // Override default ignores of eslint-config-next.
  globalIgnores([
    // Default ignores of eslint-config-next:
    ".next/**",
    "out/**",
    "build/**",
    "next-env.d.ts",
  ]),
]);

export default eslintConfig;
