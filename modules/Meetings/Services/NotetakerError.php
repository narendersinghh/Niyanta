<?php
namespace Modules\Meetings\Services;

/** Note-taker API failure; kind is rate (429, back off), auth (bad key), network, server (5xx) or error. */
class NotetakerError extends \RuntimeException {
  public function __construct(string $message, public readonly string $kind = 'error') { parent::__construct($message); } }
