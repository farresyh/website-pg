import LegalPage from "@/components/clip/LegalPage";
import { privacyDoc } from "@/lib/clip/legal";
import { serverLocale } from "@/lib/clip/server-locale";

export default async function ClipPrivacyPage() {
  return <LegalPage doc={privacyDoc(await serverLocale())} />;
}
