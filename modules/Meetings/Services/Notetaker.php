<?php
namespace Modules\Meetings\Services;

/**
 * A meeting note-taker reached with an API key (Fireflies, Fathom, tl;dv). Notetakers::PROVIDERS lists them; Notetakers runs connections and sync.
 * Errors are NotetakerError (kind rate / auth / server / network / error).
 */
interface Notetaker {
  /** key, label, header (where the key goes), hint (where to find it in the product), docs (help URL), interval (minimum minutes between syncs), backoff (minutes after 429), max (new meetings per run), blurb. */
  public static function meta(): array;
  /** Check the key with one cheap request; returns the account name or e-mail when the API tells it ('' otherwise). */
  public static function test(string $key): string;
  /** Meetings since the date (oldest first), as items ['id' => external id, 'at' => Y-m-d H:i:s|null, 'raw' => provider data]. */
  public static function since(string $key, string $since): array;
  /** One listed item to a parsed document (Parser shape, external id set), fetching the transcript / notes when the list has none. */
  public static function doc(string $key, array $item): ?array; }
