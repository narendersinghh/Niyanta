<?php
namespace Modules\Meetings\Services;

/** A Google sign-in or Calendar problem with a message written for people. Kinds: auth (connect again), setup (company setup), rate, server, network, missing, conflict, forbidden, busy, error. */
final class GoogleError extends \RuntimeException {
  public function __construct(string $message, public readonly string $kind = 'error') { parent::__construct($message); }
  /** Passes by itself: worth another automatic try later. */
  public function temporary(): bool { return in_array($this->kind, ['rate', 'server', 'network', 'busy', 'conflict'], true); } }
