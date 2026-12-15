<?php

declare(strict_types=1);

namespace Drupal\ab_term_swap\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Configures the temporary site-wide term swap.
 */
final class TermSwapSettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'ab_term_swap_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames() {
    return ['ab_term_swap.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $config = $this->config('ab_term_swap.settings');
    $form['enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Ativar a troca'),
      '#default_value' => (bool) $config->get('enabled'),
      '#description' => $this->t('Esta tela não é alterada.'),
    ];
    $form['source'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Termo original'),
      '#default_value' => $config->get('source'),
      '#description' => $this->t(
        'Ex.: Mercantil. Só o termo inteiro, com as mesmas maiúsculas.',
      ),
    ];
    $form['replacement'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Termo substituto'),
      '#default_value' => $config->get('replacement'),
      '#description' => $this->t('Ex.: Empresa 1.'),
    ];
    $form['help'] = [
      '#markup' => $this->t('A troca vale para todo o site. O texto gravado não muda.'),
    ];
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    if (!(bool) $form_state->getValue('enabled')) {
      parent::validateForm($form, $form_state);
      return;
    }
    $source = trim((string) $form_state->getValue('source'));
    if (mb_strlen($source) < 2) {
      $form_state->setErrorByName('source', $this->t(
        'Informe o termo original com pelo menos dois caracteres.',
      ));
    }
    if (trim((string) $form_state->getValue('replacement')) === '') {
      $form_state->setErrorByName('replacement', $this->t('Informe o termo substituto.'));
    }
    parent::validateForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $this->config('ab_term_swap.settings')
      ->set('enabled', (bool) $form_state->getValue('enabled'))
      ->set('source', trim((string) $form_state->getValue('source')))
      ->set('replacement', trim((string) $form_state->getValue('replacement')))
      ->save();
    parent::submitForm($form, $form_state);
  }

}
