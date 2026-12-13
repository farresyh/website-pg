'use client';

import { Input } from '@/components/ui/input';
import { SimpleSelect } from '@/components/ui/select';
import { phoneCountries, type Phone } from '@/lib/phone';
import * as React from 'react';

/**
 * ADR-116 2026-12-13 addendum: the country a number is read in, then the
 * number, on one row. The countries and the possibility check come from
 * `@/lib/phone` (generated from the storefront's).
 */
function PhoneInput({ id, value, onChange, placeholder }: { id: string; value: Phone; onChange: (value: Phone) => void; placeholder?: string }) {
    const options = React.useMemo(() => phoneCountries().map((c) => ({ value: c.code, label: `${c.flag} ${c.name} ${c.dialCode}` })), []);

    return (
        <div className="flex gap-2">
            <SimpleSelect options={options} value={value.country} onChange={(country) => onChange({ ...value, country })} className="w-44 shrink-0" />
            <Input id={id} type="tel" value={value.number} onChange={(e) => onChange({ ...value, number: e.target.value })} placeholder={placeholder} />
        </div>
    );
}

export { PhoneInput };
