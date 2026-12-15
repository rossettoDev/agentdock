<?php

declare(strict_types=1);

namespace Drupal\ab_memory;

/**
 * Turns memory text into a vector. Implementations stay replaceable.
 */
interface MemoryEmbedderInterface {

  /**
   * Embeds one document or query.
   *
   * @return list<float>
   *   A vector of a fixed dimension for this model.
   *
   * @throws \RuntimeException
   *   The embedder cannot answer. Callers keep the lexical result.
   */
  public function embed(string $text): array;

  /**
   * Names the model that produced the vector.
   */
  public function model(): string;

}
