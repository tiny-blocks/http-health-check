<?php

declare(strict_types=1);

namespace TinyBlocks\HttpHealthCheck\Internal;

enum ThrottlingCode: string
{
    case SLOW_DOWN = 'SlowDown';
    case THROTTLING = 'Throttling';
    case REQUEST_THROTTLED = 'RequestThrottled';
    case THROTTLED_EXCEPTION = 'ThrottledException';
    case THROTTLING_EXCEPTION = 'ThrottlingException';
    case REQUEST_LIMIT_EXCEEDED = 'RequestLimitExceeded';
    case EC2_THROTTLED_EXCEPTION = 'EC2ThrottledException';
    case BANDWIDTH_LIMIT_EXCEEDED = 'BandwidthLimitExceeded';
    case LIMIT_EXCEEDED_EXCEPTION = 'LimitExceededException';
    case PRIOR_REQUEST_NOT_COMPLETE = 'PriorRequestNotComplete';
    case REQUEST_THROTTLED_EXCEPTION = 'RequestThrottledException';
    case TOO_MANY_REQUESTS_EXCEPTION = 'TooManyRequestsException';
    case TRANSACTION_IN_PROGRESS_EXCEPTION = 'TransactionInProgressException';
    case PROVISIONED_THROUGHPUT_EXCEEDED_EXCEPTION = 'ProvisionedThroughputExceededException';
}
