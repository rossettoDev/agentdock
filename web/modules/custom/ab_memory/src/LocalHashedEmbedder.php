<?php

declare(strict_types=1);

namespace Drupal\ab_memory;

/**
 * Local feature-hash embedding. No network and no paid model.
 *
 * Accents fold and a short Portuguese suffix list is stripped before the
 * hash, so the proof can recover the morphology gaps of the simple
 * dictionary. A synonym that never shares a stem stays distant.
 */
final class LocalHashedEmbedder implements MemoryEmbedderInterface {

  public const MODEL = 'local-hash-v1';

  public const DIM = 128;

  private const FOLDS = [
    'á' => 'a',
    'à' => 'a',
    'ã' => 'a',
    'â' => 'a',
    'é' => 'e',
    'ê' => 'e',
    'í' => 'i',
    'ó' => 'o',
    'ô' => 'o',
    'õ' => 'o',
    'ú' => 'u',
    'ç' => 'c',
  ];

  /**
   * Longer suffixes first. The stem must keep at least four characters.
   */
  private const SUFFIXES = [
    'mente',
    'acoes',
    'adora',
    'ador',
    'acao',
    'adas',
    'ados',
    'ares',
    'eres',
    'ires',
    'ada',
    'ado',
    'ar',
    'er',
    'ir',
  ];

  /**
   * {@inheritdoc}
   */
  public function model(): string {
    return self::MODEL;
  }

  /**
   * {@inheritdoc}
   */
  public function embed(string $text): array {
    $vector = array_fill(0, self::DIM, 0.0);
    $tokens = preg_split('/[^\p{L}\p{N}]+/u', $this->fold($text), -1, PREG_SPLIT_NO_EMPTY);
    if ($tokens === FALSE || $tokens === []) {
      return $vector;
    }
    foreach ($tokens as $token) {
      $stem = $this->stem($token);
      $this->accumulate($vector, $stem, 1.0);
    }
    return $this->normalize($vector);
  }

  /**
   * Lowercases and strips Portuguese accents.
   */
  private function fold(string $text): string {
    $lower = mb_strtolower($text);
    return strtr($lower, self::FOLDS);
  }

  /**
   * Strips one inflection suffix.
   */
  private function stem(string $token): string {
    foreach (self::SUFFIXES as $suffix) {
      if (!str_ends_with($token, $suffix)) {
        continue;
      }
      $stem = substr($token, 0, -strlen($suffix));
      if (strlen($stem) >= 4) {
        return $stem;
      }
    }
    return $token;
  }

  /**
   * Adds a signed hash of one feature into the vector.
   *
   * @param list<float> $vector
   *   Vector being built.
   * @param string $feature
   *   Stem written into one coordinate.
   * @param float $weight
   *   How strongly that stem counts.
   */
  private function accumulate(array &$vector, string $feature, float $weight): void {
    $hash = sprintf('%u', crc32($feature));
    $index = (int) $hash % self::DIM;
    $sign = ((int) $hash & 1) === 1 ? -1.0 : 1.0;
    $vector[$index] += $sign * $weight;
  }

  /**
   * Scales the vector to unit length. A zero vector stays zero.
   *
   * @param list<float> $vector
   *   Raw sums.
   *
   * @return list<float>
   *   Unit vector.
   */
  private function normalize(array $vector): array {
    $sum = 0.0;
    foreach ($vector as $value) {
      $sum += $value * $value;
    }
    if ($sum <= 0.0) {
      return $vector;
    }
    $scale = sqrt($sum);
    foreach ($vector as $index => $value) {
      $vector[$index] = $value / $scale;
    }
    return $vector;
  }

}
