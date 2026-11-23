<?php

declare(strict_types=1);

namespace larsmarkusstudio\moneybird\controllers;

use Craft;
use craft\elements\User;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use GuzzleHttp\Exception\GuzzleException;
use larsmarkusstudio\moneybird\events\OAuthConnectedEvent;
use larsmarkusstudio\moneybird\models\Identity;
use larsmarkusstudio\moneybird\models\MoneybirdUser;
use larsmarkusstudio\moneybird\Plugin;
use League\OAuth2\Client\Token\AccessToken;
use yii\web\BadRequestHttpException;
use yii\web\Response;

/**
 * Drives the Moneybird OAuth flow: connect → callback → (optional pickers) →
 * (mailed confirmation when the administration has several users) →
 * create/match Craft user, store tokens, log in.
 */
class AuthController extends Controller
{
    public const EVENT_OAUTH_CONNECTED = 'oauthConnected';

    private const PENDING_SESSION_KEY = 'moneybird.pending';
    private const CONFIRM_CACHE_PREFIX = 'moneybird.confirm.';
    private const CONFIRM_MINUTES = 15;

    protected array|bool|int $allowAnonymous = ['connect', 'callback', 'select', 'confirm'];

    /**
     * Step 1: redirect the user to Moneybird's authorization screen.
     */
    public function actionConnect(): Response
    {
        // Drop anything left over from an abandoned attempt before starting fresh.
        $this->clearPending();

        // Only accept site-relative paths, never absolute URLs — otherwise a
        // crafted ?redirect= would turn the post-login redirect into an open
        // redirect (e.g. ?redirect=https://evil.com).
        $redirect = (string)Craft::$app->getRequest()->getQueryParam('redirect');
        if ($redirect !== '' && str_starts_with($redirect, '/') && !str_starts_with($redirect, '//')) {
            Craft::$app->getSession()->set('moneybird.connectRedirect', $redirect);
        }

        return $this->redirect(Plugin::getInstance()->auth->getAuthorizationUrl());
    }

    /**
     * Step 2: Moneybird redirects back here with a code. Validate state, exchange
     * the code for tokens, then resolve administration + user identity.
     */
    public function actionCallback(): Response
    {
        $request = Craft::$app->getRequest();
        $auth = Plugin::getInstance()->auth;

        if ($request->getQueryParam('error')) {
            throw new BadRequestHttpException('Moneybird authorization was denied.');
        }

        $state = $request->getQueryParam('state');
        if (!$state || $state !== $auth->getStoredState()) {
            $auth->clearStoredState();
            throw new BadRequestHttpException('Invalid OAuth state.');
        }
        $auth->clearStoredState();

        $code = (string)$request->getRequiredQueryParam('code');

        try {
            $token = $auth->requestAccessToken($code);
        } catch (\Throwable $e) {
            Craft::error('Moneybird token exchange failed: ' . $e->getMessage(), __METHOD__);
            return $this->renderRetry();
        }

        Craft::$app->getSession()->set(self::PENDING_SESSION_KEY, [
            'access_token' => $token->getToken(),
            'refresh_token' => $token->getRefreshToken(),
            'expires' => $token->getExpires(),
        ]);

        return $this->resolveOrRetry();
    }

    /**
     * Step 3 (only when ambiguous): the user picked an administration or themselves.
     */
    public function actionSelect(): Response
    {
        $this->requirePostRequest();

        $type = (string)$this->request->getRequiredBodyParam('type');
        $selection = (string)$this->request->getRequiredBodyParam('selection');
        $session = Craft::$app->getSession();

        // Only the two picker steps may write into the pending namespace.
        if (!in_array($type, ['administration', 'user'], true)) {
            throw new BadRequestHttpException('Invalid selection type.');
        }

        if (!$session->get(self::PENDING_SESSION_KEY)) {
            throw new BadRequestHttpException('No pending Moneybird connection.');
        }

        $session->set("moneybird.pending.{$type}", $selection);

        return $this->resolveOrRetry();
    }

    /**
     * Step 4 (only when the administration has several users): the link mailed to the
     * Moneybird user who was picked. Reached through a Craft route token only, so opening
     * it proves control of that mailbox, which is the proof the picker could not give.
     */
    public function actionConfirm(string $key): Response
    {
        $this->requireToken();

        $cache = Craft::$app->getCache();
        $stored = $cache->get(self::CONFIRM_CACHE_PREFIX . $key);
        $data = is_string($stored)
            ? json_decode((string)Craft::$app->getSecurity()->decryptByKey(base64_decode($stored)), true)
            : null;
        if (!is_array($data)) {
            return $this->renderRetry(); // expired with the cache entry: start over
        }

        // Started while signed in (adding Moneybird to an existing account): only that session may
        // finish it. Otherwise the picked person, opening the mail, would land in the starter's account.
        if ($data['craftUserId'] !== null && (int)$data['craftUserId'] !== (int)Craft::$app->getUser()->getId()) {
            throw new BadRequestHttpException('Open this link in the browser where you started connecting Moneybird.');
        }

        // The entry stays until it expires: mail link-scanners open the link before the person does.
        $session = Craft::$app->getSession();
        $session->set(self::PENDING_SESSION_KEY, $data['pending']);
        $data['redirect'] !== null
            ? $session->set('moneybird.connectRedirect', $data['redirect'])
            : $session->remove('moneybird.connectRedirect');

        try {
            $identity = Plugin::getInstance()->auth->getIdentity($data['pending']['access_token'], $data['administrationId']);
        } catch (GuzzleException $e) {
            Craft::error('Moneybird connection failed: ' . $e->getMessage(), __METHOD__);
            return $this->renderRetry();
        }

        return $this->finalize($data['administrationId'], $data['administrationName'], $data['moneybirdUserId'], $data['name'], $data['email'], $identity);
    }

    /**
     * Run identity resolution, falling back to a retry page if a Moneybird API
     * call fails transiently (network error, 5xx). Genuine 4xx logic errors
     * (no administrations, etc.) still surface as such.
     */
    private function resolveOrRetry(): Response
    {
        try {
            return $this->resolve();
        } catch (GuzzleException $e) {
            Craft::error('Moneybird connection failed: ' . $e->getMessage(), __METHOD__);
            return $this->renderRetry();
        }
    }

    /**
     * Disconnect the current user from Moneybird.
     */
    public function actionDisconnect(): Response
    {
        $this->requireLogin();
        $this->requirePostRequest();

        Plugin::getInstance()->auth->disconnect((int)Craft::$app->getUser()->getId());

        return $this->redirectToPostedUrl(null, UrlHelper::siteUrl());
    }

    /**
     * Resolve administration + user, showing a picker when either is ambiguous,
     * then finalise the connection.
     */
    private function resolve(): Response
    {
        $auth = Plugin::getInstance()->auth;
        $session = Craft::$app->getSession();
        $accessToken = (string)$session->get(self::PENDING_SESSION_KEY)['access_token'];

        // Administration
        $administrations = $auth->getAdministrations($accessToken);
        if ($administrations === []) {
            throw new BadRequestHttpException('No Moneybird administrations available.');
        }

        // A posted pick only counts when it is one of the options this token can see.
        $administrationId = $session->get('moneybird.pending.administration')
            ?? (count($administrations) === 1 ? $administrations[0]->id : null);
        $administrationName = null;
        $known = false;
        foreach ($administrations as $a) {
            if ($a->id === $administrationId) {
                $administrationName = $a->name;
                $known = true;
                break;
            }
        }

        if (!$known) {
            $session->remove('moneybird.pending.administration');
            return $this->renderPicker('administration', array_map(
                static fn($a) => ['id' => $a->id, 'label' => $a->name],
                $administrations,
            ));
        }

        // User within the administration
        $users = $auth->getUsers($accessToken, $administrationId);
        if ($users === []) {
            throw new BadRequestHttpException('No Moneybird users available.');
        }

        $moneybirdUserId = $session->get('moneybird.pending.user')
            ?? (count($users) === 1 ? $users[0]->id : null);

        $selectedUser = null;
        foreach ($users as $u) {
            if ($u->id === $moneybirdUserId) {
                $selectedUser = $u;
                break;
            }
        }

        if ($selectedUser === null) {
            $session->remove('moneybird.pending.user');
            return $this->renderPicker('user', array_map(
                static fn($u) => ['id' => $u->id, 'label' => trim($u->name . ' ' . ($u->email ? "({$u->email})" : ''))],
                $users,
            ));
        }

        // Moneybird has no /me: with several users the pick is a claim, not proof, and anyone who
        // shares the administration could pick someone else. Proven only when this session is
        // already the Craft user linked to that Moneybird user; otherwise that person's mailbox decides.
        $currentUserId = Craft::$app->getUser()->getId();
        $proven = $currentUserId !== null && $auth->findUserIdByMoneybirdUserId($selectedUser->id) === (int)$currentUserId;
        if (count($users) > 1 && !$proven) {
            return $this->requestConfirmation($administrationId, $administrationName, $selectedUser);
        }

        $identity = $auth->getIdentity($accessToken, $administrationId);

        return $this->finalize($administrationId, $administrationName, $selectedUser->id, $selectedUser->name, $selectedUser->email, $identity);
    }

    /**
     * Park the half-finished connection (encrypted, in the cache) and mail a one-time link to the
     * Moneybird user who was picked; actionConfirm() finishes it. Nothing is stored or logged in here.
     */
    private function requestConfirmation(string $administrationId, ?string $administrationName, MoneybirdUser $user): Response
    {
        if (!$user->email) {
            throw new BadRequestHttpException('This Moneybird user has no email address to confirm the sign-in with.');
        }

        $session = Craft::$app->getSession();
        $userId = Craft::$app->getUser()->getId();
        $key = Craft::$app->getSecurity()->generateRandomString(32);
        $data = [
            'pending' => $session->get(self::PENDING_SESSION_KEY),
            'administrationId' => $administrationId,
            'administrationName' => $administrationName,
            'moneybirdUserId' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'redirect' => $session->get('moneybird.connectRedirect'),
            'craftUserId' => $userId !== null ? (int)$userId : null,
        ];
        Craft::$app->getCache()->set(
            self::CONFIRM_CACHE_PREFIX . $key,
            base64_encode(Craft::$app->getSecurity()->encryptByKey((string)json_encode($data))),
            self::CONFIRM_MINUTES * 60,
        );

        // 3 uses, not 1: mail link-scanners (Outlook Safe Links) open the link before the person does.
        $token = Craft::$app->getTokens()->createToken(
            ['craft-moneybird/auth/confirm', ['key' => $key]],
            3,
            new \DateTime('+' . self::CONFIRM_MINUTES . ' minutes'),
        );
        $params = [
            'app' => Craft::$app->getSystemName(),
            'name' => $user->name,
            'administration' => $administrationName ?? $administrationId,
            'minutes' => self::CONFIRM_MINUTES,
            'url' => UrlHelper::siteUrl('', [Craft::$app->getConfig()->getGeneral()->tokenParam => $token]),
        ];

        try {
            $sent = Craft::$app->getMailer()->compose()
                ->setTo($user->email)
                ->setSubject(Craft::t('craft-moneybird', 'Confirm your sign-in to {app}', $params))
                ->setTextBody(Craft::t('craft-moneybird', "Hi {name},\n\nSomeone is connecting the Moneybird administration \"{administration}\" to {app} as you. Was that you? Then confirm with this link (valid for {minutes} minutes):\n\n{url}\n\nNot you? Ignore this mail: nothing happens without the link.", $params))
                ->send();
        } catch (\Throwable $e) {
            Craft::error('Moneybird confirmation mail failed: ' . $e->getMessage(), __METHOD__);
            $sent = false;
        }

        $this->clearPending();

        if (!$sent) {
            return $this->renderRetry();
        }

        return $this->renderTemplate('craft-moneybird/_confirm', ['email' => $user->email]);
    }

    private function finalize(
        string $administrationId,
        ?string $administrationName,
        string $moneybirdUserId,
        ?string $name,
        ?string $email,
        ?Identity $identity,
    ): Response {
        $auth = Plugin::getInstance()->auth;
        $session = Craft::$app->getSession();
        $pending = $session->get(self::PENDING_SESSION_KEY);

        $effectiveEmail = $email ?: $identity?->email ?: "moneybird-{$moneybirdUserId}@moneybird.invalid";
        $isNewUser = false;

        // Link strictly by Moneybird user ID — never by email. Matching on an
        // (unverified, partly free-form) Moneybird email would let a crafted
        // account take over an existing Craft user.
        $existingUserId = $auth->findUserIdByMoneybirdUserId($moneybirdUserId);
        $user = $existingUserId !== null
            ? Craft::$app->getUsers()->getUserById($existingUserId)
            : null;

        // Login-then-connect: an already signed-in user is linking a Moneybird
        // account to their existing Craft user. The Craft session proves the
        // human, the OAuth handshake proves Moneybird ownership — so we attach
        // to the current user rather than minting a duplicate. Still no email
        // matching (Moneybird emails are unverified); identity comes from the
        // live session.
        if ($user === null && !Craft::$app->getUser()->getIsGuest()) {
            $user = Craft::$app->getUser()->getIdentity();
        }

        // First-time connection: create a Craft user. The completed Moneybird
        // OAuth handshake is the gate here, so this works regardless of Craft's
        // global allowPublicRegistration setting (which only guards the
        // built-in front-end signup form, not programmatic creation).
        if ($user === null) {
            // Refuse up front if the email is already taken (incl. trashed users —
            // Craft's uniqueness check counts them). Otherwise createUser() saves
            // the element, then activateUser() throws on the duplicate, leaking a
            // half-created user on every retry. An existing account must link via
            // login-then-connect, not by minting a duplicate.
            $emailTaken = User::find()
                ->email($effectiveEmail)
                ->status(null)   // any status: suspended/pending/inactive included
                ->trashed(null)  // and trashed — Craft's uniqueness counts them too
                ->exists();
            if ($emailTaken) {
                throw new BadRequestHttpException(
                    "A Craft account already exists for {$effectiveEmail}. Log in to that account first, then connect Moneybird to link it."
                );
            }

            $user = $this->createUser($name, $effectiveEmail);
            $isNewUser = true;
        }

        if ($user === null) {
            throw new BadRequestHttpException('Could not resolve a Craft user for this Moneybird account.');
        }

        $token = new AccessToken([
            'access_token' => $pending['access_token'],
            'refresh_token' => $pending['refresh_token'],
            'expires' => $pending['expires'],
        ]);
        $auth->saveTokens((int)$user->id, $moneybirdUserId, $administrationId, $token, $administrationName);

        $redirectUrl = $session->get('moneybird.connectRedirect');
        $this->clearPending();

        // Log in for a real duration, not the request's PHP session: Yii only sends
        // the auto-login identity cookie when the duration is > 0, so login($user)
        // alone meant every browser restart or session GC forced a whole new OAuth
        // round-trip. Same resolution Craft's own SSO service uses.
        $generalConfig = Craft::$app->getConfig()->getGeneral();
        $duration = $generalConfig->rememberedUserSessionDuration ?: $generalConfig->userSessionDuration;
        Craft::$app->getUser()->login($user, $duration);

        $event = new OAuthConnectedEvent();
        $event->user = $user;
        $event->moneybirdUserId = $moneybirdUserId;
        $event->administrationId = $administrationId;
        $event->identity = $identity;
        $event->isNewUser = $isNewUser;
        $event->redirectUrl = $redirectUrl;
        $this->trigger(self::EVENT_OAUTH_CONNECTED, $event);

        // Never with the request's token: after a mailed confirmation it is still valid (3 uses), Craft
        // adds it to the URLs it builds, and the landing page would run auth/confirm again.
        return $this->redirect(UrlHelper::removeParam(
            $event->redirectUrl ?? UrlHelper::siteUrl(),
            Craft::$app->getConfig()->getGeneral()->tokenParam,
        ));
    }

    private function createUser(?string $name, string $email): ?User
    {
        $user = new User();
        $user->email = $email;
        $user->username = $email;
        $user->fullName = $name ?: '';

        if (!Craft::$app->getElements()->saveElement($user)) {
            Craft::error('Failed to create Craft user for Moneybird login: '
                . implode(', ', $user->getFirstErrors()), __METHOD__);
            return null;
        }

        Craft::$app->getUsers()->activateUser($user);

        return $user;
    }

    private function renderPicker(string $type, array $options): Response
    {
        return $this->renderTemplate('craft-moneybird/_picker', [
            'type' => $type,
            'options' => $options,
        ]);
    }

    /**
     * Wipe all transient OAuth-flow state from the session.
     */
    private function clearPending(): void
    {
        $session = Craft::$app->getSession();
        $session->remove(self::PENDING_SESSION_KEY);
        $session->remove('moneybird.pending.administration');
        $session->remove('moneybird.pending.user');
        $session->remove('moneybird.connectRedirect');
    }

    /**
     * Show a "try again" page after a transient failure. Re-links to connect,
     * preserving the original ?redirect= target if one was set.
     */
    private function renderRetry(): Response
    {
        $redirect = Craft::$app->getSession()->get('moneybird.connectRedirect');

        return $this->renderTemplate('craft-moneybird/_retry', [
            'retryUrl' => UrlHelper::actionUrl(
                'craft-moneybird/auth/connect',
                $redirect ? ['redirect' => $redirect] : [],
            ),
        ]);
    }
}
