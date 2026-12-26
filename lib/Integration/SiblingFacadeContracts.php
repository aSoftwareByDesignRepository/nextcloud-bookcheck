<?php

declare(strict_types=1);

namespace OCA\BookCheck\Integration;

/**
 * Versioned sibling facade contracts for BookCheck's cross-app surface.
 */
final class SiblingFacadeContracts
{
	public const LEARNCHECK_APP = 'learncheck';
	public const LEARNCHECK_COMPLETION_FACADE = 'OCA\\LearnCheck\\Public\\LearnCheckCompletionFacade';
	public const LEARNCHECK_COMPLETION_MIN_VERSION = 1;

	public const AUDIOCHECK_APP = 'audiocheck';
	public const AUDIOCHECK_READ_FACADE = 'OCA\\AudioCheck\\Public\\AudioCheckReadFacade';
	public const AUDIOCHECK_READ_MIN_VERSION = 1;

	public const VAULTCHECK_APP = 'vaultcheck';
	public const VAULTCHECK_SECRET_FACADE = 'OCA\\VaultCheck\\Public\\VaultSecretRefFacade';
	public const VAULTCHECK_SECRET_MIN_VERSION = 1;

	// Optional reference-card siblings (capability-probed).
	public const OPTIONAL_SIBLINGS = [
		'notescheck' => 'OCA\\NotesCheck\\Public\\NotesCheckReferenceFacade',
		'memocheck' => 'OCA\\MemoCheck\\Public\\MemoCheckReferenceFacade',
		'ticketcheck' => 'OCA\\Ticketcheck\\Public\\TicketCheckReferenceFacade',
		'surveycheck' => 'OCA\\SurveyCheck\\Public\\SurveyCheckReferenceFacade',
		'privacycheck' => 'OCA\\PrivacyCheck\\Public\\PrivacyCheckReferenceFacade',
		'flowcheck' => 'OCA\\FlowCheck\\Public\\FlowCheckReferenceFacade',
	];

	private function __construct()
	{
	}
}
