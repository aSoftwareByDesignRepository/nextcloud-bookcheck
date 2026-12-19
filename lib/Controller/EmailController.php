<?php

declare(strict_types=1);

namespace OCA\BookCheck\Controller;

use OCA\BookCheck\Middleware\Attribute\Throttle;
use OCA\BookCheck\AppInfo\Application;
use OCA\BookCheck\Exception\NotFoundException;
use OCA\BookCheck\Exception\ValidationException;
use OCA\BookCheck\Service\EmailPreflightService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;
use OCA\BookCheck\Support\ScalarValue;

/**
 * FM-15: email delivery preflight. No message is sent by this controller.
 */
class EmailController extends Controller
{
	public function __construct(
		IRequest $request,
		private EmailPreflightService $preflight,
		private LoggerInterface $logger,
		private ?string $userId,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[NoAdminRequired]
	#[Throttle(bucket: 'email-preflight', userLimit: 20, userPeriod: 60, ipLimit: 40, ipPeriod: 60)]
	public function preflight(): DataResponse
	{
		return $this->wrap(function () {
			$bookId = $this->request->getParam('bookId');
			if (!is_numeric($bookId)) {
				throw new ValidationException('Choose a book.', ['bookId' => 'invalid']);
			}
			$deviceType = ScalarValue::string($this->request->getParam('deviceType', 'kindle'));
			$override = $this->request->getParam('overrideFormat');
			$preferred = $this->request->getParam('recipientPreferredFormat');
			$subject = ScalarValue::string($this->request->getParam('subject', 'Your book'));
			return ['preflight' => $this->preflight->resolve(
				$this->uid(),
				(int)$bookId,
				$deviceType,
				is_string($override) && $override !== '' ? $override : null,
				is_string($preferred) && $preferred !== '' ? $preferred : null,
				mb_substr($subject, 0, 200),
			)];
		});
	}

	private function uid(): string
	{
		$uid = (string)($this->userId ?? '');
		if ($uid === '') {
			throw new NotFoundException();
		}
		return $uid;
	}

	private function wrap(callable $fn): DataResponse
	{
		try {
			return new DataResponse(array_merge(['ok' => true], $fn()));
		} catch (ValidationException $e) {
			return new DataResponse([
				'ok' => false,
				'success' => false,
				'error' => 'validation_error',
				'message' => $e->getMessage(),
				'fields' => (object)$e->getFields(),
			], Http::STATUS_UNPROCESSABLE_ENTITY);
		} catch (NotFoundException) {
			return new DataResponse([
				'ok' => false,
				'success' => false,
				'error' => 'not_found',
				'message' => 'Not found.',
				'fields' => (object)[],
			], Http::STATUS_NOT_FOUND);
		} catch (\Throwable $e) {
			$this->logger->error('BookCheck email preflight failed', ['exception' => $e]);
			return new DataResponse([
				'ok' => false,
				'success' => false,
				'error' => 'server_error',
				'message' => 'Something went wrong. Please try again.',
				'fields' => (object)[],
			], Http::STATUS_INTERNAL_SERVER_ERROR);
		}
	}
}
