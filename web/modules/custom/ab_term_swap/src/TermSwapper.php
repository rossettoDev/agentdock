<?php

declare(strict_types=1);

namespace Drupal\ab_term_swap;

/**
 * Replaces one whole term in visible HTML, leaving stored content alone.
 */
final class TermSwapper {

  /**
   * Tags whose inner text is submitted or executed, not displayed as copy.
   */
  private const SKIP_TAGS = ['script', 'style', 'textarea'];

  /**
   * Attributes that people can read. Values and URLs stay unchanged.
   */
  private const VISIBLE_ATTRIBUTES = [
    'alt',
    'title',
    'placeholder',
    'aria-label',
    'aria-description',
    'aria-placeholder',
  ];

  /**
   * AJAX keys that must keep the original term.
   */
  private const UNTOUCHED_KEYS = [
    'command',
    'href',
    'method',
    'selector',
    'settings',
    'url',
  ];

  /**
   * Replaces the term in a plain-text fragment.
   */
  public function swapText(string $text, string $source, string $replacement): string {
    if ($source === '' || $source === $replacement || !str_contains($text, $source)) {
      return $text;
    }
    $pattern = '/(?<![\p{L}\p{N}_])' . preg_quote($source, '/') . '(?![\p{L}\p{N}_])/u';
    $safe = htmlspecialchars($replacement, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $updated = preg_replace_callback(
      $pattern,
      static fn (): string => $safe,
      $text,
    );
    return is_string($updated) ? $updated : $text;
  }

  /**
   * Replaces the term in HTML text and in visible attributes.
   */
  public function swapHtml(string $html, string $source, string $replacement): string {
    if ($source === '' || $source === $replacement || !str_contains($html, $source)) {
      return $html;
    }
    $parts = preg_split('/(<[^>]*>)/u', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === FALSE) {
      return $html;
    }
    $depth = 0;
    foreach ($parts as $index => $part) {
      if ($part === '') {
        continue;
      }
      if ($part[0] === '<') {
        if ($depth === 0) {
          $parts[$index] = $this->swapAttributes($part, $source, $replacement);
        }
        $depth = max(0, $depth + $this->skipDelta($part));
        continue;
      }
      if ($depth === 0) {
        $parts[$index] = $this->swapText($part, $source, $replacement);
      }
    }
    return implode('', $parts);
  }

  /**
   * Replaces the term in nested values, such as AJAX commands.
   */
  public function swapStructure(mixed $value, string $source, string $replacement, ?string $key = NULL): mixed {
    if ($key !== NULL && in_array($key, self::UNTOUCHED_KEYS, TRUE)) {
      return $value;
    }
    if (is_string($value) || (is_object($value) && method_exists($value, '__toString'))) {
      $string = (string) $value;
      if (str_contains($string, '<')) {
        return $this->swapHtml($string, $source, $replacement);
      }
      return $this->swapText($string, $source, $replacement);
    }
    if (!is_array($value)) {
      return $value;
    }
    foreach ($value as $child_key => $child) {
      $name = is_string($child_key) ? $child_key : NULL;
      $value[$child_key] = $this->swapStructure($child, $source, $replacement, $name);
    }
    return $value;
  }

  /**
   * Replaces the term in attributes that people can see.
   */
  private function swapAttributes(string $tag, string $source, string $replacement): string {
    $names = implode('|', self::VISIBLE_ATTRIBUTES);
    $pattern = '/(?<=\s)(' . $names . ')(\s*=\s*)'
      . '([\'"])(.*?)\3/isu';
    $updated = preg_replace_callback(
      $pattern,
      function (array $matches) use ($source, $replacement): string {
        $value = $this->swapText($matches[4], $source, $replacement);
        return $matches[1] . $matches[2] . $matches[3] . $value . $matches[3];
      },
      $tag,
    );
    return is_string($updated) ? $updated : $tag;
  }

  /**
   * Tracks tags whose contents must stay untouched.
   */
  private function skipDelta(string $tag): int {
    foreach (self::SKIP_TAGS as $name) {
      $opens = preg_match('/^<\s*' . $name . '\b/i', $tag) === 1;
      $self_closing = preg_match('/\/\s*>$/', $tag) === 1;
      if ($opens && !$self_closing) {
        return 1;
      }
      if (preg_match('/^<\s*\/\s*' . $name . '\b/i', $tag) === 1) {
        return -1;
      }
    }
    return 0;
  }

}
