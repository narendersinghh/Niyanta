<?php
namespace Modules\Meetings\Services;

/** Fireflies API failure (kept for callers that catch it by name); kind is rate (429, back off), auth (bad key), network or error. */
final class FirefliesError extends NotetakerError {}
