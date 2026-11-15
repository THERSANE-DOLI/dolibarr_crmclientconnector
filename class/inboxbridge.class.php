<?php
/* Copyright (C) 2026 THERSANE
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
 * \file        class/inboxbridge.class.php
 * \ingroup     crmclientconnector
 * \brief       Bridge to the module inbox (optional): the email accounts of crmclientconnector given to inbox
 */

/**
 * crmclientconnector plugs into inbox, never the reverse: inbox does not know this module. Through the hooks of
 * inbox (context "inbox"), crmclientconnector:
 * - gives the mailbox of an address unknown to inbox (inboxResolveAccount): reading of a mail by its Message-ID by
 *   another module (quoteassist) while the mailboxes are not in inbox yet;
 * - offers its email accounts to the import of inbox (inboxAccountImportSources).
 * Nothing here runs when inbox is not installed. The data of crmclientconnector are never changed.
 */
class CrmClientConnectorInboxBridge
{
	/** @var DoliDB */
	protected $db;

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * @return bool inbox is enabled with its class of mailboxes
	 */
	public static function inboxAvailable()
	{
		if (!isModEnabled('inbox')) {
			return false;
		}
		if (!class_exists('InboxAccount')) {
			dol_include_once('/inbox/class/inboxaccount.class.php');
		}

		return class_exists('InboxAccount');
	}

	/**
	 * Email accounts whose IMAP access is set up (server and credentials of their connection mode)
	 *
	 * @return EmailAccount[]
	 */
	protected function usableAccounts()
	{
		dol_include_once('/crmclientconnector/class/emailaccount.class.php');
		dol_include_once('/crmclientconnector/class/antispamimap.class.php');
		$out = array();
		$rows = $this->db->getRows("SELECT rowid FROM ".$this->db->prefix()."crmclientconnector_emailaccount ORDER BY email_account LIMIT 1000");
		foreach (is_array($rows) ? $rows : array() as $row) {
			$account = new EmailAccount($this->db);
			if ($account->fetch((int) $row->rowid) > 0 && isValidEmail(trim((string) $account->email_account))) {
				$out[] = $account;
			}
		}

		return $out;
	}

	/**
	 * Mailbox of inbox (not saved) for an email account, with the credentials of its connection mode
	 *
	 * @param EmailAccount $account   Email account
	 * @param bool         $forImport For the import: the master mode stays a master mode (the master user is set once in
	 *                                inbox), else the master login and password are given for this reading
	 * @return InboxAccount
	 */
	public function toInboxAccount($account, $forImport = false)
	{
		$server = CrmClientConnectorAntispamImap::getServer($account);
		$mode = CrmClientConnectorAntispamImap::getAuthMode($account);
		$box = new InboxAccount($this->db);
		$box->email = strtolower(trim((string) $account->email_account));
		$box->label = trim((string) $account->label);
		$box->connector = 'imap';
		$box->imap_host = (string) $server['host'];
		$box->imap_port = (int) $server['port'];
		$box->imap_encryption = in_array($server['encryption'], array('ssl', 'tls'), true) ? $server['encryption'] : 'ssl';
		$box->imap_validate_cert = getDolGlobalInt('CRMCLIENTCONNECTOR_ANTISPAM_IMAP_VALIDATE_CERT', 1);
		$box->status = InboxAccount::STATUS_ACTIVE;
		if ($mode === 'login') {
			$box->imap_auth_mode = InboxAccount::AUTH_LOGIN;
			$box->imap_login = trim((string) $account->antispam_login);
			$box->setImapPassword((string) dolDecrypt((string) $account->antispam_password));
		} elseif ($forImport) {
			$box->imap_auth_mode = InboxAccount::AUTH_MASTER;
		} else {
			$box->imap_auth_mode = InboxAccount::AUTH_LOGIN;
			$box->imap_login = CrmClientConnectorAntispamImap::getLogin($account);
			$box->setImapPassword(getDolGlobalString('CRMCLIENTCONNECTOR_ANTISPAM_MASTER_PASSWORD'));
		}
		// Sending: same host, SSL port 465, same credentials (to confirm by the test of inbox)
		$box->smtp_host = '';
		$box->smtp_port = 465;
		$box->smtp_encryption = 'ssl';
		$box->smtp_same_credentials = 1;
		if (!empty($account->fk_user)) {
			$box->type = InboxAccount::TYPE_PERSONAL;
			$box->fk_user_owner = (int) $account->fk_user;
		} else {
			$box->type = InboxAccount::TYPE_SHARED;
		}

		return $box;
	}

	/**
	 * Mailbox of an address, for the reading by Message-ID of inbox (hook inboxResolveAccount)
	 *
	 * @param string $mailbox Email address, lower case
	 * @return InboxAccount|null
	 */
	public function resolve($mailbox)
	{
		foreach ($this->usableAccounts() as $account) {
			if (strtolower(trim((string) $account->email_account)) === $mailbox
				&& CrmClientConnectorAntispamImap::getConfigurationError($account) === '') {
				return $this->toInboxAccount($account, false);
			}
		}

		return null;
	}

	/**
	 * Email accounts offered to the import of inbox (hook inboxAccountImportSources), in the format of inbox. The
	 * password is given in clear to inbox, which encrypts it again; it never reaches the browser.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function importRows()
	{
		$out = array();
		foreach ($this->usableAccounts() as $account) {
			$box = $this->toInboxAccount($account, true);
			$row = array(
				'email' => $box->email,
				'label' => $box->label,
				'type' => $box->type,
				'fk_user_owner' => $box->fk_user_owner,
				'connector' => 'imap',
				'imap_host' => $box->imap_host,
				'imap_port' => $box->imap_port,
				'imap_encryption' => $box->imap_encryption,
				'imap_auth_mode' => $box->imap_auth_mode,
				'imap_login' => (string) $box->imap_login,
				'imap_password' => $box->getImapPassword(),
				'smtp_port' => 465,
				'smtp_encryption' => 'ssl',
			);
			if ($box->imap_host === '') {
				// Account without IMAP server: imported as a draft, server to fill in
				unset($row['imap_host']);
			}
			$out[] = $row;
		}

		return $out;
	}
}
