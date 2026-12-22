<?php
namespace Core;

/** The action was already done (approved, rejected, logged, converted...): nothing changed and nothing is wrong. Shown as a note, not an error. */
final class AlreadyDone extends \DomainException {
  /** Messages raised in this request: a controller that flashes one of them as an error shows it as a note instead. */
  public static array $seen = [];
  public function __construct(string $message) { parent::__construct($message); self::$seen[$message] = true; }

  /** "This leave request was already approved by Narender Singh on 22 Dec 2026 06:37 PM. Nothing was changed." */
  public static function by(string $what, string $status, $userId, ?string $at): self {
    $who = $userId ? DB::value('SELECT name FROM users WHERE id=?', [(int) $userId]) : null;
    return new self('This '.$what.' was already '.$status.($who ? ' by '.$who : '').($at ? ' on '.fdatetime($at) : '').'. Nothing was changed.'); } }
