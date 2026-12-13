<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Erasure;

use LogicException;

/** @api The product's API key adapter cannot safely filter by organisation. */
final class OrganisationScopeUnsupportedException extends LogicException {}
