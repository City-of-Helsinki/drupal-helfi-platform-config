<?php

declare(strict_types=1);

namespace Drupal\hdbt_admin_tools\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\user\OneTimeAuthentication;
use Drupal\user\UserInterface;

/**
 * Provides the form for reset the chosen user password.
 *
 * @package Drupal\hdbt_admin_tools\Form
 */
class UserLoginLink extends FormBase {

  public function __construct(
    protected readonly OneTimeAuthentication $oneTimeAuthentication,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'user_login_link_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?AccountInterface $user = NULL): array {
    if ($user) {
      $form_state->set('account', $user);
      $form['#title'] = $this->t('Reset password');

      $values = $form_state->getValues();

      $form['title'] = [
        '#markup' => "<h2>{$this->t('One-time login link for %user_name', ['%user_name' => $user->getAccountName()], ['context' => 'HDBT Admin tools - One-time login link'])}</h2>",
      ];

      $message = "<p>{$this->t('<strong>Do not send the one time link via MS Teams</strong> or any other instant messaging application!<br />Doing so will invalidate the login link, and it will become useless.', [], ['context' => 'HDBT Admin tools - One-time login link'])}</p>";
      $message .= "<p>{$this->t('Copy and send the one-time login link to the user via <strong>email</strong>.', [], ['context' => 'HDBT Admin tools - One-time login link'])}</p>";
      $form['message'] = [
        '#markup' => $message,
      ];

      if (empty($values)) {
        $form['submit_instructions'] = [
          '#markup' => "<p>{$this->t('Click the button below to generate a one-time login link for <strong>%user_name</strong>.', ['%user_name' => $user->getAccountName()], ['context' => 'HDBT Admin tools - One-time login link'])}</p>",
        ];

        $form['actions']['submit'] = [
          '#type' => 'submit',
          '#value' => $this->t('Generate the URL', [], ['context' => 'HDBT Admin tools - One-time login link']),
        ];
      }
      else {
        $form['time_limit'] = [
          '#markup' => "<p>{$this->t("This link is valid for %hr. Do not visit the URL yourself as it will invalidate the login link.", ['%hr' => $this->config('user.settings')->get('password_reset_timeout') / 3600 . 'h'], ['context' => 'HDBT Admin tools - One-time login link'])}</p>",
        ];

        $form['link'] = [
          '#markup' => "<p><code>{$values['login_url']}</code></p>",
        ];
      }
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    if (!$form_state->get('account')->id()) {
      $this->messenger()->addError($this->t('There was an error with the account.'));
      return;
    }

    $form_state->setRebuild();
    $user = $form_state->get('account');
    assert($user instanceof UserInterface);
    $form_state->setValue('user_name', $user->getAccountName());
    $form_state->setValue('login_url', $this->oneTimeAuthentication->generateOneTimeLoginUrl($user)->toString());
  }

}
