<?php

namespace App\Services\Accounting;

/**
 * ADR-083 2026-11-25 addendum, decision 5: every kind of record that moves
 * real money, and so needs a proof file or a written reason before its
 * month closes. Internal envelope transfers and profit allocations, CHIP
 * money (proved by the settlement file) and ledger-only movements are not
 * here.
 */
enum EvidenceSubject: string
{
    case EnvelopePosting = 'envelope_posting';
    case SupplierTransfer = 'supplier_transfer';
    case WalletManualCredit = 'wallet_manual_credit';
    case WalletClosureRefund = 'wallet_closure_refund';
    case VoucherCashRefund = 'voucher_cash_refund';
    case Withdrawal = 'withdrawal';
    /** ADR-083 2026-12-29 addendum, decision 8: not one movement but a cash account's balance at a month end. */
    case BankStatement = 'bank_statement';

    public function label(): string
    {
        return match ($this) {
            self::EnvelopePosting => 'Envelope posting',
            self::SupplierTransfer => 'Supplier transfer',
            self::WalletManualCredit => 'Purchase Balance manual credit',
            self::WalletClosureRefund => 'Closed account refund',
            self::VoucherCashRefund => 'Voucher cash refund',
            self::Withdrawal => 'Payout',
            self::BankStatement => 'Bank statement',
        };
    }
}
