<?php

declare(strict_types=1);

namespace Qiick\ApiKeys\Contracts;

/**
 * @api Opts an updated erasure adapter into receiving verified text identifiers.
 * The adapter must select rows by structured links before redacting any text.
 */
interface ApiKeyLinkedTextErasureRepositoryContract extends ApiKeyErasureRepositoryContract {}
