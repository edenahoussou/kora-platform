<?php

namespace App\Modules\Payments\Data;

enum PaymentRefundDestination: string
{
    case PartnerManual = 'partner_manual';
    case KoraManual = 'kora_manual';
    case WalletCash = 'wallet_cash';
    case CompanyCredit = 'company_credit';
    case AgencyCash = 'agency_cash';
    case ProviderExternal = 'provider_external';
    case OutOfBand = 'out_of_band';
}
