<?php

namespace App\Services\InventoryAudit;

enum FindingCategory: string
{
    case DuplicateConfirmed = 'DUPLICATE_CONFIRMED';
    case DuplicateProbable = 'DUPLICATE_PROBABLE';
    case StockInconsistency = 'STOCK_INCONSISTENCY';
    case IncompleteHistory = 'INCOMPLETE_HISTORY';
    case LegitimateOperation = 'LEGITIMATE_OPERATION';
    case ManualReview = 'MANUAL_REVIEW';
}
