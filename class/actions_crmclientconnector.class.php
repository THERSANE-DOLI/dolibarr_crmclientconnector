<?php
/* Copyright (C) 2025 Administrateur SuperAdmin
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    class/actions_crmclientconnector.class.php
 * \ingroup crmclientconnector
 * \brief   Hook overload for crmclientconnector.
 */

if (file_exists(DOL_DOCUMENT_ROOT.'/core/class/commonhookactions.class.php')) {
	require_once DOL_DOCUMENT_ROOT.'/core/class/commonhookactions.class.php';
} else {
	// Dolibarr 18: the class does not exist yet
	require_once __DIR__.'/../backport/core/class/commonhookactions.class.php';
}

/**
 * Class ActionsCRMClientConnector
 */
class ActionsCRMClientConnector extends CommonHookActions
{
	/**
	 * @var DoliDB Database handler.
	 */
	public $db;

	/**
	 * @var string Error code (or message)
	 */
	public $error = '';

	/**
	 * @var string[] Errors
	 */
	public $errors = array();

	/**
	 * @var mixed[] Hook results. Propagated to $hookmanager->resArray for later reuse
	 */
	public $results = array();

	/**
	 * @var ?string String displayed by executeHook() immediately after return
	 */
	public $resprints;

	/**
	 * Constructor
	 *
	 * @param	DoliDB	$db      Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Overloading the doActions function : replacing the parent's function with the one below.
	 *
	 * On the Propal/Commande/Ticket/agenda event/Project create form (context
	 * 'propalcard'/'ordercard'/'ticketcard'/'actioncard'/'projectcard'), the Thunderbird doliconnector
	 * extension may open the create page with ?action=create&accountEmail=...&msgId=... so the
	 * InterfaceCRMClientConnectorTriggers trigger can link the new object to the originating mail
	 * once created (see PROPAL_CREATE/ORDER_CREATE/TICKET_CREATE/ACTION_CREATE/PROJECT_CREATE handling there).
	 * Those query params are only present on the initial GET though : Dolibarr's create form posts
	 * back to action=add/create without echoing them (and none of comm/propal/card.php,
	 * commande/card.php, ticket/card.php or comm/action/card.php print a hook's resprints from
	 * inside the create form, so injecting hidden fields there is not an option). They are stashed
	 * in session here instead, and consumed/cleared by the trigger once the object is created.
	 * The project create form (context 'projectcard', projet/card.php) does print formObjectOptions,
	 * but goes through the same session stash so every type follows one single path.
	 *
	 * @param	array<string,mixed>	$parameters	Array of parameters
	 * @param	CommonObject		$object		The object to process (Propal, Commande, Ticket, ActionComm or Project here)
	 * @param	string				$action		'create', 'add', ...
	 * @param	HookManager			$hookmanager	Hook manager
	 * @return	int								0 < on error, 0 on success (no action taken), 1 to replace standard code
	 */
	public function doActions($parameters, &$object, &$action, $hookmanager)
	{
		if (!in_array($parameters['currentcontext'], array('propalcard', 'ordercard', 'ticketcard', 'actioncard', 'projectcard'))) {
			return 0;
		}

		if ($action != 'create') {
			return 0;
		}

		$accountEmail = GETPOST('accountEmail', 'alpha');
		$msgId = GETPOST('msgId', 'alpha');

		if (!empty($accountEmail) && !empty($msgId)) {
			// Kept for the creation of this type of object only, and for a limited time: the pending link must not be
			// used by an unrelated creation later (ex: a link to a create page opened by mistake, then another document)
			$elements = array('propalcard' => 'propal', 'ordercard' => 'commande', 'ticketcard' => 'ticket', 'actioncard' => 'action', 'projectcard' => 'project');
			$_SESSION['crmclientconnector_pending_accountemail'] = $accountEmail;
			$_SESSION['crmclientconnector_pending_msgid'] = $msgId;
			$_SESSION['crmclientconnector_pending_element'] = $elements[$parameters['currentcontext']];
			$_SESSION['crmclientconnector_pending_date'] = dol_now();
		}

		return 0;
	}

	/**
	 * Hook of inbox (context "inbox"): mailbox of an address unknown to inbox, for the reading of a mail by its
	 * Message-ID by another module while the mailboxes are not in inbox yet
	 *
	 * @param	array<string,mixed>	$parameters	Parameters: mailbox (address, lower case)
	 * @param	mixed				$object		Not used
	 * @param	string				$action		Not used
	 * @param	HookManager			$hookmanager	Hook manager
	 * @return	int								1 when a mailbox is given (in $this->results['account']), else 0
	 */
	public function inboxResolveAccount($parameters, &$object, &$action, $hookmanager)
	{
		dol_include_once('/crmclientconnector/class/inboxbridge.class.php');
		if (!CrmClientConnectorInboxBridge::inboxAvailable() || empty($parameters['mailbox'])) {
			return 0;
		}
		$bridge = new CrmClientConnectorInboxBridge($this->db);
		$account = $bridge->resolve(strtolower(trim((string) $parameters['mailbox'])));
		if ($account === null) {
			return 0;
		}
		$this->results = array('account' => $account);

		return 1;
	}

	/**
	 * Hook of inbox (context "inbox"): the email accounts of crmclientconnector offered to the import of inbox
	 *
	 * @param	array<string,mixed>	$parameters	Parameters
	 * @param	mixed				$object		Not used
	 * @param	string				$action		Not used
	 * @param	HookManager			$hookmanager	Hook manager
	 * @return	int								0 (other modules may declare sources too)
	 */
	public function inboxAccountImportSources($parameters, &$object, &$action, $hookmanager)
	{
		global $langs;

		dol_include_once('/crmclientconnector/class/inboxbridge.class.php');
		if (!CrmClientConnectorInboxBridge::inboxAvailable()) {
			return 0;
		}
		$langs->load('crmclientconnector@crmclientconnector');
		$bridge = new CrmClientConnectorInboxBridge($this->db);
		$this->results = array('crmclientconnector' => array('label' => $langs->transnoentitiesnoconv('ModuleCRMClientConnectorName'), 'accounts' => $bridge->importRows()));

		return 0;
	}
}
