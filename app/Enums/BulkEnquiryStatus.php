<?php

namespace App\Enums;

enum BulkEnquiryStatus: string
{
    case New = 'new';
    case Contacted = 'contacted';
    case Closed = 'closed';
}
