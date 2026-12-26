<?php

namespace App\Enums;

/**
 * LHDN's payment mode codes: https://sdk.myinvois.hasil.gov.my/codes/payment-methods/ (read 2026-12-26)
 */
enum PaymentMethod: string
{
    case Cash = '01';
    case Cheque = '02';
    case BankTransfer = '03';
    case CreditCard = '04';
    case DebitCard = '05';
    case EWallet = '06';
    case DigitalBank = '07';
    case Others = '08';
}
