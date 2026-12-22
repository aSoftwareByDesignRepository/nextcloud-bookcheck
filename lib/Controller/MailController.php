<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\SecretUnavailableException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Middleware\Attribute\Throttle;
use OCA\BookCheck\Service\MailAccountService;
use OCA\BookCheck\Service\MailPermissionService;
use OCA\BookCheck\Service\MailSendService;
use OCA\BookCheck\Service\MailTemplateService;
use OCA\BookCheck\Support\ScalarValue;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

/**
 * FM-15 email API: mail identities, recipients, send queue and history.
 * All rows are owner-scoped; secrets are write-only.
 */
class MailController extends Controller
{
	public function __construct(
		IRequest $request,
		private MailAccountService $accounts,
		private MailTemplateService $templates,
		private MailPermissionService $permissions,
		private MailSendService $sends,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	public function providers(): DataResponse
	{
		return $this->wrap(fn() => ['providers' => $this->accounts->listProviders($this->uid())]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'email-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function createProvider(): DataResponse
	{
		return $this->wrap(fn() => ['provider' => $this->accounts->createProvider($this->uid(), $this->providerFields())]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'email-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function updateProvider(int $providerId): DataResponse
	{
		return $this->wrap(fn() => ['provider' => $this->accounts->updateProvider($this->uid(), $providerId, $this->providerFields())]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'email-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function deleteProvider(int $providerId): DataResponse
	{
		return $this->wrap(function () use ($providerId): array {
			$this->accounts->deleteProvider($this->uid(), $providerId);
			return ['deleted' => true];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'email-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function defaultProvider(int $providerId): DataResponse
	{
		return $this->wrap(function () use ($providerId): array {
			$this->accounts->setDefaultProvider($this->uid(), $providerId);
			return ['providers' => $this->accounts->listProviders($this->uid())];
		});
	}

	#[NoAdminRequired]
	public function recipients(): DataResponse
	{
		return $this->wrap(fn() => ['recipients' => $this->accounts->listRecipients($this->uid())]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'email-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function createRecipient(): DataResponse
	{
		return $this->wrap(fn() => ['recipient' => $this->accounts->createRecipient($this->uid(), $this->recipientFields())]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'email-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function updateRecipient(int $recipientId): DataResponse
	{
		return $this->wrap(fn() => ['recipient' => $this->accounts->updateRecipient($this->uid(), $recipientId, $this->recipientFields())]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'email-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function deleteRecipient(int $recipientId): DataResponse
	{
		return $this->wrap(function () use ($recipientId): array {
			$this->accounts->deleteRecipient($this->uid(), $recipientId);
			return ['deleted' => true];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'email-send', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function send(): DataResponse
	{
		return $this->wrap(function (): array {
			$this->requireSendPermission();
			$bookId = $this->request->getParam('bookId');
			$recipientId = $this->request->getParam('recipientId');
			if (!is_numeric($bookId) || !is_numeric($recipientId)) {
				throw new ValidationException('Choose a book and a recipient.', ['bookId' => 'required']);
			}
			$override = $this->request->getParam('overrideFormat');
			$key = $this->request->getParam('idempotencyKey');
			$templateId = $this->request->getParam('templateId');
			$send = $this->sends->send(
				$this->uid(),
				(int)$bookId,
				(int)$recipientId,
				is_string($override) && $override !== '' ? $override : null,
				is_string($key) && $key !== '' ? $key : null,
				is_numeric($templateId) ? (int)$templateId : null,
			);
			// Bounded inline attempt for immediate feedback; the background job
			// is the retry path and the CAS claim prevents double delivery.
			$this->sends->process(3);
			return ['send' => $this->sends->getSend($this->uid(), (int)$send['id'])];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'email-send', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function sendGroup(): DataResponse
	{
		return $this->wrap(function (): array {
			$this->requireSendPermission();
			$bookId = $this->request->getParam('bookId');
			$groupId = $this->request->getParam('groupId');
			if (!is_numeric($bookId) || !is_numeric($groupId)) {
				throw new ValidationException('Choose a book and a group.', ['groupId' => 'required']);
			}
			$override = $this->request->getParam('overrideFormat');
			$key = $this->request->getParam('idempotencyKey');
			$templateId = $this->request->getParam('templateId');
			$result = $this->sends->sendToGroup(
				$this->uid(),
				(int)$bookId,
				(int)$groupId,
				is_string($override) && $override !== '' ? $override : null,
				is_string($key) && $key !== '' ? $key : null,
				is_numeric($templateId) ? (int)$templateId : null,
			);
			$this->sends->process(5);
			return $result;
		});
	}

	#[NoAdminRequired]
	public function history(): DataResponse
	{
		return $this->wrap(function (): array {
			$limit = $this->request->getParam('limit', 50);
			return ['sends' => $this->sends->history($this->uid(), is_numeric($limit) ? (int)$limit : 50)];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'email-send', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function resend(int $sendId): DataResponse
	{
		return $this->wrap(function () use ($sendId): array {
			$this->requireSendPermission();
			$send = $this->sends->resend($this->uid(), $sendId);
			$this->sends->process(1);
			return ['send' => $this->sends->getSend($this->uid(), (int)$send['id'])];
		});
	}

	/* ---------------------------------- groups ---------------------------------- */

	#[NoAdminRequired]
	public function groups(): DataResponse
	{
		return $this->wrap(fn() => ['groups' => $this->accounts->listGroups($this->uid())]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'email-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function createGroup(): DataResponse
	{
		return $this->wrap(function (): array {
			$ids = $this->request->getParam('recipientIds', []);
			return ['group' => $this->accounts->createGroup($this->uid(), (string)$this->request->getParam('name', ''), is_array($ids) ? $ids : [])];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'email-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function updateGroup(int $groupId): DataResponse
	{
		return $this->wrap(function () use ($groupId): array {
			$fields = [];
			if ($this->request->getParam('name') !== null) {
				$fields['name'] = $this->request->getParam('name');
			}
			$ids = $this->request->getParam('recipientIds');
			if (is_array($ids)) {
				$fields['recipientIds'] = $ids;
			}
			return ['group' => $this->accounts->updateGroup($this->uid(), $groupId, $fields)];
		});
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'email-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function deleteGroup(int $groupId): DataResponse
	{
		return $this->wrap(function () use ($groupId): array {
			$this->accounts->deleteGroup($this->uid(), $groupId);
			return ['deleted' => true];
		});
	}

	/* ---------------------------------- templates ---------------------------------- */

	#[NoAdminRequired]
	public function templates(): DataResponse
	{
		return $this->wrap(fn() => ['templates' => $this->templates->listTemplates($this->uid())]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'email-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function createTemplate(): DataResponse
	{
		return $this->wrap(fn() => ['template' => $this->templates->createTemplate($this->uid(), $this->templateFields())]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'email-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function updateTemplate(int $templateId): DataResponse
	{
		return $this->wrap(fn() => ['template' => $this->templates->updateTemplate($this->uid(), $templateId, $this->templateFields())]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'email-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function deleteTemplate(int $templateId): DataResponse
	{
		return $this->wrap(function () use ($templateId): array {
			$this->templates->deleteTemplate($this->uid(), $templateId);
			return ['deleted' => true];
		});
	}

	/* ---------------------------------- preferences + permission ---------------------------------- */

	#[NoAdminRequired]
	public function preferences(): DataResponse
	{
		return $this->wrap(fn() => ['preferences' => $this->accounts->getPreferences($this->uid())]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'email-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function savePreferences(): DataResponse
	{
		return $this->wrap(function (): array {
			$fields = [];
			foreach (['defaultRecipientId', 'defaultTemplateId'] as $key) {
				if ($this->request->getParam($key) !== null) {
					$fields[$key] = $this->request->getParam($key);
				}
			}
			return ['preferences' => $this->accounts->savePreferences($this->uid(), $fields)];
		});
	}

	#[NoAdminRequired]
	public function permission(): DataResponse
	{
		return $this->wrap(fn() => [
			'canSend' => $this->permissions->canSend($this->uid()),
			'isAdmin' => $this->accessIsAdmin(),
		]);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'email-write', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function setPermission(): DataResponse
	{
		return $this->wrap(function (): array {
			$target = (string)$this->request->getParam('userId', '');
			$allowed = $this->request->getParam('allowed') === true || $this->request->getParam('allowed') === '1';
			return ['allowed' => $this->permissions->setForUser($this->uid(), $target, $allowed)];
		});
	}

	private function requireSendPermission(): void
	{
		if (!$this->permissions->canSend($this->uid())) {
			throw new \OCA\BookCheck\Exception\ForbiddenException('Sending books by email is not allowed for your account.');
		}
	}

	private function accessIsAdmin(): bool
	{
		return \OCP\Server::get(\OCA\BookCheck\Service\AccessControlService::class)->isAppAdmin($this->uid());
	}

	/** @return array<string,mixed> */
	private function templateFields(): array
	{
		$fields = [];
		foreach (['name', 'subject', 'body'] as $key) {
			if ($this->request->getParam($key) !== null) {
				$fields[$key] = $this->request->getParam($key);
			}
		}
		return $fields;
	}

	/** @return array<string,mixed> */
	private function providerFields(): array
	{
		$fields = [];
		foreach (['name', 'host', 'port', 'secure', 'username', 'password', 'fromName', 'fromAddress'] as $key) {
			if ($this->request->getParam($key) !== null) {
				$fields[$key] = $this->request->getParam($key);
			}
		}
		return $fields;
	}

	/** @return array<string,mixed> */
	private function recipientFields(): array
	{
		$fields = [];
		foreach (['name', 'email', 'deviceType', 'preferredFormat', 'isDefault'] as $key) {
			if ($this->request->getParam($key) !== null) {
				$fields[$key] = $this->request->getParam($key);
			}
		}
		return $fields;
	}

	private function wrap(callable $fn): DataResponse
	{
		try {
			return new DataResponse(array_merge(['ok' => true], $fn()));
		} catch (ValidationException $e) {
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'validation_error',
				'message' => $e->getMessage(), 'fields' => (object)$e->getFields(),
			], Http::STATUS_UNPROCESSABLE_ENTITY);
		} catch (SecretUnavailableException $e) {
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'secret_unavailable',
				'message' => $e->getMessage(), 'fields' => (object)['password' => 'reenter'],
			], Http::STATUS_CONFLICT);
		} catch (\OCA\BookCheck\Exception\ForbiddenException $e) {
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'forbidden',
				'message' => $e->getMessage(), 'fields' => (object)$e->getFields(),
			], Http::STATUS_FORBIDDEN);
		} catch (NotFoundException) {
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'not_found',
				'message' => 'Not found.', 'fields' => (object)[],
			], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			$this->logger->error('BookCheck email API failed', ['exception' => $e]);
			return new DataResponse([
				'ok' => false, 'success' => false, 'error' => 'server_error',
				'message' => 'Something went wrong. Please try again.', 'fields' => (object)[],
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}

	private function uid(): string
	{
		$uid = (string)($this->userId ?? '');
		if ($uid === '') {
			throw new NotFoundException();
		}
		return $uid;
	}
}
