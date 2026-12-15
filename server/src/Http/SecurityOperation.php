<?php

declare(strict_types=1);

// Copyright (c) 2026 青岛沙盒创意网络科技有限公司
// SPDX-License-Identifier: MIT

namespace Sandadmin\Http;

/** SecurityController 的静态分派键；不用可变 callable，保持 TypePHP 可编译。 */
enum SecurityOperation
{
    case MfaStatus;
    case StartMfaEnrollment;
    case ConfirmMfaEnrollment;
    case ReplaceRecoveryCodes;
    case DestroyMfa;
    case ResetUserMfa;
    case VerifySudo;
}
