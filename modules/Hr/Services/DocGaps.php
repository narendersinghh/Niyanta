<?php
namespace Modules\Hr\Services;
use Core\DraftText;

/** Documents Goraiya writes are finished texts: nothing in them waits for a person to fill it in. The work is done by Core\DraftText. */
final class DocGaps {
  public static function has(string $html): bool { return DraftText::has($html); }
  /** Clean document HTML without its gaps. */
  public static function strip(string $html): string { return DraftText::strip($html); } }
