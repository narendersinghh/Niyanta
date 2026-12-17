<?php
namespace Modules\Mcp\Services;

/**
 * What AI apps never receive, whoever is signed in: salary and payroll, employee and company bank details, tax and ID numbers.
 * Tools about pay are hidden, records about pay are dropped, sensitive fields are removed and account numbers inside text are masked.
 */
final class Redact {
  private const TOOL = '/payslip|payroll|salar|compensation|bank/i';
  private const KEY = '/(^|_)(salary|salaries|ctc|compensation|payslips?|payroll|net_pay|gross_pay|basic_pay|take_home|deductions?|total_deductions|allowances?|bank|bank_[a-z_]*|[a-z_]*_bank|account_no|account_number|acct_no|ifsc|iban|swift|bic|routing|sort_code|upi|upi_id|vpa|tax_id|tax_id_enc|pan|pan_no|aadhaar|aadhar|ssn|passport|passport_no|uan|esic?|pf|pf_no|payment_details|payment_instructions|remit_to)(_|$)/i';
  private const ROW = '/payslip|payroll|salar|bank/i';

  public static function tool(string $name): bool { return (bool) preg_match(self::TOOL, $name); }

  /** A tool's JSON result with sensitive parts removed (anything that is not JSON is only masked). */
  public static function json(string $text): string {
    $j = json_decode($text, true);
    if (!is_array($j)) { return self::mask($text); }
    return json_encode(self::walk($j), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '{}'; }

  private static function walk(array $a): array {
    $list = array_is_list($a); $out = [];
    foreach ($a as $k => $v) {
      if (is_string($k) && preg_match(self::KEY, $k)) { continue; }
      if (is_array($v)) {
        if ($list && self::payRow($v)) { continue; }
        $out[$k] = self::walk($v); }
      else { $out[$k] = is_string($v) ? self::mask($v) : $v; } }
    return $list ? array_values($out) : $out; }

  /** A search hit or list row about pay or bank details (by its type or link). */
  private static function payRow(array $r): bool {
    foreach (['type', 'kind', 'url'] as $k) { if (isset($r[$k]) && is_string($r[$k]) && preg_match(self::ROW, $r[$k])) { return true; } }
    return false; }

  /** Masks bank account numbers, IFSC, IBAN and SWIFT codes, PAN and Aadhaar numbers inside free text (notes, terms, descriptions). */
  public static function mask(string $s): string {
    if ($s === '' || !preg_match('/\d|[A-Z]{4}/', $s)) { return $s; }
    return preg_replace([
      '/\b((?:a\/c|acc(?:oun)?t|acct|bank|iban|upi|vpa)\b[^\n\d]{0,25})[\d][\d \-]{5,}\d/i',
      '/\b[A-Z]{4}0[A-Z0-9]{6}\b/',
      '/\b[A-Z]{2}\d{2}[A-Z0-9]{11,30}\b/',
      '/\b((?:swift|bic)\b[^\n\w]{0,5}(?:code)?[^\n\w]{0,5})[A-Z]{6}[A-Z0-9]{2}(?:[A-Z0-9]{3})?\b/i',
      '/\b[A-Z]{5}\d{4}[A-Z]\b/',
      '/\b\d{4}[ \-]?\d{4}[ \-]?\d{4}\b/',
      '/\b[\w.\-]{2,}@(?:ok)?(?:sbi|hdfc|icici|axis|ybl|paytm|upi|apl|ibl|axl|kotak|barodampay|pnb|unionbank|idfcbank|yesbank)\b/i',
    ], ['$1[hidden]', '[hidden]', '[hidden]', '$1[hidden]', '[hidden]', '[hidden]', '[hidden]'], $s) ?? $s; } }
