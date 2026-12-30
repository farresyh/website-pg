{{-- A plain text file, so nothing is escaped. ADR-083 2026-12-30 addendum: what the system can check is listed only while it is missing. --}}
Month-end pack — {!! $label !!}: documents from outside the system

This pack holds everything the system records. Attach these as well:

@foreach($missing as $proof)
[ ] {!! $proof['subject_label'] !!}: {!! $proof['description'] !!}
@endforeach
[ ] Digiflazz deposit statement (mutasi deposit) for {!! $label !!}
@foreach($gateways as $gateway)
[ ] {!! $gateway !!} invoices / monthly statement for {!! $label !!}
@endforeach
[ ] Loan agreement(s) for the director loans shown in the director accounts
[ ] Anything paid outside the system that is not in 02-transaction-register

@if($explained !== [])
No file, but a written reason (read it in 10-proofs/index.csv):

@foreach($explained as $proof)
- {!! $proof['subject_label'] !!}: {!! $proof['description'] !!}
@endforeach

@endif
Every other proof is in 10-proofs/ (see 10-proofs/index.csv).
