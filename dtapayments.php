<?php
/* Swiss payments from ESR to DTA
 * Copyright (C) 2016 Aarboard AG, Andre Schild
 *
 */

/**
 *	\file		dtapayments.php
 *	\ingroup	swisspayments
 *	\brief		Create DTA payment items
 */

// Load Dolibarr environment (works whether the module lives in htdocs/ or htdocs/custom/)
$res = 0;
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
}
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME']; $tmp2 = realpath(__FILE__); $i = strlen($tmp) - 1; $j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--; $j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
	$res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
	$res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
}
if (!$res && file_exists("../main.inc.php")) {
	$res = @include "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

global $db, $langs, $user;

require_once(DOL_DOCUMENT_ROOT."/core/class/html.formother.class.php");
require_once(DOL_DOCUMENT_ROOT."/core/class/html.formfile.class.php");
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/paymentterm.class.php';
require_once(DOL_DOCUMENT_ROOT.'/contrat/class/contrat.class.php');
require_once(DOL_DOCUMENT_ROOT.'/core/class/discount.class.php');
require_once(DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php');
require_once(DOL_DOCUMENT_ROOT."/core/lib/functions2.lib.php");
require_once(DOL_DOCUMENT_ROOT.'/core/lib/invoice.lib.php');
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/paiementfourn.class.php';

$langs->load('companies');
$langs->load('bills');
$langs->load('banks');
$langs->load('compta');

dol_include_once('/custom/swisspayments/class/swisspayments.class.php');
dol_include_once('/custom/swisspayments/class/swisspaymentssoc.class.php');
dol_include_once('/custom/swisspayments/class/swisspaymentspayh.class.php');
dol_include_once('/custom/swisspayments/class/swisspaymentspayl.class.php');

// Load translation files required by the page
$langs->load("swisspayments@swisspayments");

// Get parameters
$id = GETPOST('id', 'int');
$action = GETPOST('action', 'aZ09');

// Access control
if (swisspayments_user_socid($user) > 0) {
	// External user
	accessforbidden();
}

if (! swisspayments_user_has_right($user, 'swisspayments', 'paydta', 'dopay')) accessforbidden();

// Apply any pending DB schema migration after a plain file/zip update (no module
// disable/re-enable needed). No-op once the schema-version constant is up to date.
swisspayments_check_db_version($db, $conf);

$socid=GETPOST('socid','int');
$option = GETPOST('option');

// Security check
if (swisspayments_user_socid($user) > 0)
{
	$action = '';
	$socid = swisspayments_user_socid($user);
}

$sortfield = GETPOST("sortfield",'alpha');
$sortorder = GETPOST("sortorder",'alpha');

$search_ref = GETPOST('search_ref','alpha');
$search_ref_supplier = GETPOST('search_ref_supplier','alpha');
$search_company = GETPOST('search_company','alpha');
$search_amount_no_tax = GETPOST('search_amount_no_tax','alpha');
$search_amount_all_tax = GETPOST('search_amount_all_tax','alpha');

if (! $sortfield) $sortfield="f.date_lim_reglement";
if (! $sortorder) $sortorder="ASC";

if (GETPOST("button_removefilter_x") || GETPOST("button_removefilter")) // Both test are required to be compatible with all browsers
{
	$search_ref="";
	$search_ref_supplier="";
	$search_company="";
	$search_amount_no_tax="";
	$search_amount_all_tax="";
}


if (isset($_REQUEST["createDTAPay"]))
{
    $factIDS= explode(";", $_REQUEST["factures"]);
    //dol_syslog("Factures to pay: " . var_export($factIDS, true));
    $accountid= (int) GETPOST('accountid', 'int');

    // The debit account must be one the current entity may use (its own or one shared
    // with it through multicompany) - never trust the posted id.
    if (swisspayments_mod_enabled('banque'))
    {
        $accountOk = false;
        if ($accountid > 0)
        {
            $resAcc = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."bank_account WHERE rowid = ".$accountid." AND clos = 0 AND entity IN (".getEntity('bank_account').")");
            $accountOk = ($resAcc && $db->num_rows($resAcc) > 0);
        }
        if (! $accountOk)
        {
            dol_syslog("dtapayments.php: bank account ".$accountid." not allowed for entity ".$conf->entity, LOG_WARNING);
            setEventMessage($langs->trans('SwpBankAccountNotAllowed'), 'errors');
            $error++;
        }
    }
    
    // The batch number must be unique within the company (DB key: payident + entity).
    // Check up front for a readable message instead of a raw duplicate-key error.
    $postedPayident = trim((string) GETPOST('num_paiement', 'alphanohtml'));
    if (! $error && $postedPayident !== '')
    {
        $resPi = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."swisspayments_payh WHERE payident = '".$db->escape($postedPayident)."' AND entity = ".((int) $conf->entity));
        if ($resPi && $db->num_rows($resPi) > 0)
        {
            setEventMessage($langs->trans('SwpPayIdentExists', $postedPayident), 'errors');
            $error++;
        }
    }

    $dtaPayments;
    
    $datepaye = dol_mktime(12, 0, 0, GETPOST('remonth'), GETPOST('reday'), GETPOST('reyear'));
    $db->begin();
    
    $payh= new Swisspaymentspayh($db);
    $payh->payident= $_POST['num_paiement'];
    $res= $error ? 0 : $payh->create($user);
    if ($error)
    {
        // Invalid bank account: nothing is created, the transaction is rolled back below.
    }
    else if ($res < 0)
    {
        setEventMessage($payh->error, 'errors');
        $error++;
    }
    else
    {
        foreach ($factIDS as $factid )
        {
            // The input is pre-filled with price() (localised, e.g. "1'234.50" / "1,234.50"),
            // so normalise it: core passes multicurrency amounts through unparsed.
            $amount= price2num(GETPOST('amount_' . $factid, 'alpha'), 'MT');
            if ($amount > 0)
            {
                // Creation de la ligne paiement
                $paiement = new PaiementFourn($db);
                if (is_int($datepaye) )
                {
                    $paiement->datepaye     = $datepaye;
                }
                else
                {
                    $paiement->datepaye     = $_POST['datelimite_' . $factid];;
                }
                $paiement->paiementid   = $_POST['paiementid']; // Type of payment
                $paiement->num_paiement = $_POST['num_paiement'];
                $paiement->amounts      = [$factid => $amount];   // Array of amounts
                $paiement->note         = $_POST['comment'] . "-" . $factid;
                //$paiement->facid        = $factid;

                //dol_syslog("Factures to pay: " . var_export($paiement, true));
                if (! $error)
                {
                    $paiement_id = $paiement->create($user, 1); // Close facture if completly payed
                    if ($paiement_id < 0)
                    {
                        setEventMessage($paiement->error, 'errors');
                        $error++;
                    }
                    else
                    {
                        $dtaPayments[$factid]= $paiement_id;
                    }
                }

                if (! $error)
                {
                    $result=$paiement->addPaymentToBank($user,'payment_supplier','(SupplierInvoicePayment)',$accountid,'','');
                    if ($result < 0)
                    {
                        setEventMessage($paiement->error, 'errors');
                        $error++;
                    }
                    else
                    {
                        $payl= new Swisspaymentspayl($db);
                        $payl->fk_payh= $payh->id;
                        $payl->fk_payementfourn= $paiement_id;
                        $result= $payl->create($user);
                        if ($result < 0)
                        {
                            setEventMessage($payl->error, 'errors');
                            $error++;
                        }
                    }
                }
            }
        }
    }

    if (! $error)
    {
        $db->commit();

        dol_syslog("Payments to include in DTA file: " . var_export($dtaPayments, true));
        $qParams= "payh=" . $payh->id;
        $loc = DOL_URL_ROOT.'/custom/swisspayments/dtafile.php?'.$qParams;
        header('Location: '.$loc);
        exit;
    }
    else
    {
        $db->rollback();
    }
}

/*
 * View
 */


$now=dol_now();

llxHeader('',$langs->trans("BillsSuppliersUnpaid"));

$title=$langs->trans("BillsSuppliersUnpaid");

?>
<script language="javascript" type="text/javascript">
	function checkAll() {
		jQuery(".checkElement").attr('checked', true);
		var valeur = parseFloat(jQuery("#totalAmount")[0].innerHTML);
		jQuery("#selectedAmount")[0].innerHTML = valeur;
		jQuery("#selectedAmountHuman")[0].innerHTML = Math.round((valeur) * 100) / 100;
	}

	function checkNone() {
		jQuery(".checkElement").attr('checked', false);
		jQuery("#selectedAmount")[0].innerHTML = "0";
		jQuery("#selectedAmountHuman")[0].innerHTML = "0";
	}
	
	function recalculeMontant(cb, montant) {
	 var valeur = parseFloat(jQuery("#selectedAmount")[0].innerHTML);
		if (cb.checked) {
			jQuery("#selectedAmount")[0].innerHTML = valeur + montant;
			jQuery("#selectedAmountHuman")[0].innerHTML = Math.round((valeur + montant) * 100) / 100;
		}
		else if (!cb.checked) {
			jQuery("#selectedAmount")[0].innerHTML = valeur - montant;
			jQuery("#selectedAmountHuman")[0].innerHTML = Math.round((valeur - montant) * 100)/100;
		}
	}
</script>
<?php

$facturestatic=new FactureFournisseur($db);
$companystatic=new Societe($db);

if (swisspayments_user_has_right($user, 'fournisseur', 'facture', 'lire'))
{
	$sql = "SELECT s.rowid as socid, s.nom as name, s.zip, s.town,";
	$sql.= " f.rowid, f.ref, f.ref_supplier, f.total_ht, f.total_ttc,";
	$sql.= " f.datef as df, f.date_lim_reglement as datelimite, ";
	$sql.= " f.paye as paye, f.rowid as facid, f.fk_statut";
	$sql.= " ,sum(pf.amount) as am";
	// Payments are made against the gross amount (incl. VAT), like core's supplier payment page.
	$sql.= " ,f.total_ttc-IFNULL(sum(pf.amount),0) as stilltopay";
	$sql.= " ,sff.esrpartynr, sff.esrline, sff.iban as billiban, sr.rowid as ribid, sr.iban_prefix, sr.bic ";
	if (! swisspayments_user_has_right($user, 'societe', 'client', 'voir') && ! $socid) $sql .= ", sc.fk_soc, sc.fk_user ";
	$sql.= " FROM ".MAIN_DB_PREFIX."societe as s";
	if (! swisspayments_user_has_right($user, 'societe', 'client', 'voir') && ! $socid) $sql .= ", ".MAIN_DB_PREFIX."societe_commerciaux as sc";
	$sql.= " LEFT JOIN ".MAIN_DB_PREFIX."facture_fourn as f on  f.fk_soc = s.rowid";
	$sql.= " LEFT JOIN ".MAIN_DB_PREFIX."paiementfourn_facturefourn as pf ON f.rowid=pf.fk_facturefourn ";
	$sql.= " LEFT JOIN ".MAIN_DB_PREFIX."swisspayments_factf as sff ON f.rowid=sff.fk_factid AND sff.entity IN (".getEntity('swisspaymentsfactf').") ";
	$sql.= " LEFT JOIN ".MAIN_DB_PREFIX."societe_rib sr ON s.rowid=sr.fk_soc and default_rib=1 ";
	$sql.= " WHERE f.entity = ".$conf->entity;
	$sql.= " AND f.fk_soc = s.rowid";
	$sql.= " AND f.paye = 0 AND f.fk_statut = 1";
	if ($option == 'late') $sql.=" AND f.date_lim_reglement < '".$db->idate(dol_now() - $conf->facture->fournisseur->warning_delay)."'";
	if (! swisspayments_user_has_right($user, 'societe', 'client', 'voir') && ! $socid) $sql .= " AND s.rowid = sc.fk_soc AND sc.fk_user = " .$user->id;
	if ($socid) $sql .= " AND s.rowid = ".$socid;

	if (GETPOST('filtre'))
	{
		$filtrearr = explode(",", GETPOST('filtre', 'alphanohtml'));
		foreach ($filtrearr as $fil)
		{
			$filt = explode(":", $fil);
			// Only allow a plain column name and escape the value (prevents SQL injection).
			if (count($filt) == 2 && preg_match('/^[a-zA-Z0-9_.]+$/', $filt[0]))
			{
				$sql .= " AND " . $filt[0] . " = '" . $db->escape($filt[1]) . "'";
			}
		}
	}

	if ($search_ref)
	{
		$sql .= " AND f.ref LIKE '%".$db->escape($search_ref)."%'";
	}
	if ($search_ref_supplier)
	{
		$sql .= " AND f.ref_supplier LIKE '%".$db->escape($search_ref_supplier)."%'";
	}

	if ($search_company)
	{
		$sql .= " AND s.nom LIKE '%".$db->escape($search_company)."%'";
	}

	if ($search_amount_no_tax)
	{
		$sql .= " AND f.total_ht = '".$db->escape($search_amount_no_tax)."'";
	}

	if ($search_amount_all_tax)
	{
		$sql .= " AND f.total_ttc = '".$db->escape($search_amount_all_tax)."'";
	}

	if (dol_strlen(GETPOST('sf_re')) > 0)
	{
		$sql .= " AND f.ref_supplier LIKE '%".$db->escape(GETPOST('sf_re'))."%'";
	}

	// Every non-aggregated column must be listed: MySQL 5.7+ rejects the query otherwise
	// (ONLY_FULL_GROUP_BY is on by default); sff/sr are not functionally dependent on f/s.
	$sql.= " GROUP BY s.rowid, s.nom, s.zip, s.town, f.rowid, f.ref, f.ref_supplier, f.total_ht, f.total_ttc, f.datef, f.date_lim_reglement, f.paye, f.fk_statut";
	$sql.= ", sff.esrpartynr, sff.esrline, sff.iban, sr.rowid, sr.iban_prefix, sr.bic";
	if (! swisspayments_user_has_right($user, 'societe', 'client', 'voir') && ! $socid) $sql .= ", sc.fk_soc, sc.fk_user ";
        // $sql .= " having esrpartynr is not null or (iban_prefix is not null and bic is not null) ";
	$sql.=$db->order($sortfield,$sortorder);
	if (! in_array("f.ref_supplier",explode(',',$sortfield))) $sql.= ", f.ref_supplier DESC";
        
	$resql = $db->query($sql);
	if ($resql)
	{
		$num = $db->num_rows($resql);

		if ($socid)
		{
			$soc = new Societe($db);
			$soc->fetch($socid);
		}

		$param ='';
		if ($socid) $param.="&socid=".$socid;

		if ($search_ref)         	$param.='&amp;search_ref='.urlencode($search_ref);
		if ($search_ref_supplier)	$param.='&amp;search_ref_supplier='.urlencode($search_ref_supplier);
		if ($search_company)     	$param.='&amp;search_company='.urlencode($search_company);
		if ($search_amount_no_tax)	$param.='&amp;search_amount_no_tax='.urlencode($search_amount_no_tax);
		if ($search_amount_all_tax) $param.='&amp;search_amount_all_tax='.urlencode($search_amount_all_tax);

		$param.=($option?"&option=".$option:"");
		if (! empty($late)) $param.='&late='.urlencode($late);
		$urlsource=str_replace('&amp;','&',$param);

		$titre=($socid?$langs->trans("BillsSuppliersUnpaidForCompany",$soc->name):$langs->trans("BillsSuppliersUnpaid"));

		if ($option == 'late')
                {
                    $titre.=' ('.$langs->trans("Late").')';
                }
                else
                {
                    $titre.=' ('.$langs->trans("All").')';
                }

		$link='';
		if (empty($option)) $link='<a href="'.$_SERVER["PHP_SELF"].'?option=late'.($socid?'&socid='.$socid:'').'">'.$langs->trans("ShowUnpaidLateOnly").'</a>';
		elseif ($option == 'late') $link='<a href="'.$_SERVER["PHP_SELF"].'?'.($socid?'&socid='.$socid:'').'">'.$langs->trans("ShowUnpaidAll").'</a>';
		print_fiche_titre($titre,$link);

		print_barre_liste('','',$_SERVER["PHP_SELF"],$param,$sortfield,$sortorder,'',0);	// We don't want pagination on this page
		$i = 0;
                $form=new Form($db);
		print '<form method="post" action="'.$_SERVER["PHP_SELF"].'" name="createDTA">';
        print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<table class="liste" width="100%">';
		print '<tr class="liste_titre">';
		print_liste_field_titre($langs->trans("Ref"),$_SERVER["PHP_SELF"],"f.rowid","",$param,"",$sortfield,$sortorder);
		print_liste_field_titre($langs->trans("RefSupplier"),$_SERVER["PHP_SELF"],"f.ref_supplier","",$param,"",$sortfield,$sortorder);
		print_liste_field_titre($langs->trans("Date"),$_SERVER["PHP_SELF"],"f.datef","",$param,'align="center"',$sortfield,$sortorder);
		print_liste_field_titre($langs->trans("DateDue"),$_SERVER["PHP_SELF"],"f.date_lim_reglement","",$param,'align="center"',$sortfield,$sortorder);
		print_liste_field_titre($langs->trans("Company"),$_SERVER["PHP_SELF"],"s.nom","",$param,"",$sortfield,$sortorder);
		print_liste_field_titre($langs->trans("AmountHT"),$_SERVER["PHP_SELF"],"f.total_ht","",$param,'align="right"',$sortfield,$sortorder);
		print_liste_field_titre($langs->trans("AmountTTC"),$_SERVER["PHP_SELF"],"f.total_ttc","",$param,'align="right"',$sortfield,$sortorder);
		print_liste_field_titre($langs->trans("AlreadyPaid"),$_SERVER["PHP_SELF"],"am","",$param,'align="right"',$sortfield,$sortorder);
		print_liste_field_titre($langs->trans("SwpStillOpen"),$_SERVER["PHP_SELF"],"am","",$param,'align="right"',$sortfield,$sortorder);
		print_liste_field_titre($langs->trans("SwpPay"),$_SERVER["PHP_SELF"],"am","",$param,'align="right"',$sortfield,$sortorder);
		print_liste_field_titre($langs->trans("Status"),$_SERVER["PHP_SELF"],"fk_statut,paye,am","",$param,'align="right"',$sortfield,$sortorder);
		//print_liste_field_titre("Bezahlen");
		print "</tr>\n";

		// Lines with filter fields
		print '<tr class="liste_titre">';
		print '<td class="liste_titre">';
		print '<input class="flat" size="8" type="text" name="search_ref" value="'.$search_ref.'"></td>';
		print '<td class="liste_titre">';
		print '<input class="flat" size="8" type="text" name="search_ref_supplier" value="'.$search_ref_supplier.'"></td>';
		print '<td class="liste_titre">&nbsp;</td>';
		print '<td class="liste_titre">&nbsp;</td>';
		print '<td class="liste_titre" align="left">';
		print '<input class="flat" type="text" size="6" name="search_company" value="'.$search_company.'">';
		print '</td><td class="liste_titre" align="right">';
		print '<input class="flat" type="text" size="8" name="search_amount_no_tax" value="'.$search_amount_no_tax.'">';
		print '</td><td class="liste_titre" align="right">';
		print '<input class="flat" type="text" size="8" name="search_amount_all_tax" value="'.$search_amount_all_tax.'">';
		print '</td><td class="liste_titre">&nbsp;';
		print '</td><td class="liste_titre">&nbsp;';
		print '</td><td class="liste_titre" colspan="2" align="right">';
		print '<input type="image" class="liste_titre" name="button_search" src="'.img_picto($langs->trans("Search"),'search.png','','',1).'" value="'.dol_escape_htmltag($langs->trans("Search")).'" title="'.dol_escape_htmltag($langs->trans("Search")).'">';
		print '<input type="image" class="liste_titre" name="button_removefilter" src="'.img_picto($langs->trans("Search"),'searchclear.png','','',1).'" value="'.dol_escape_htmltag($langs->trans("RemoveFilter")).'" title="'.dol_escape_htmltag($langs->trans("RemoveFilter")).'">';
		print "</td>";
                /*
                if ($conf->use_javascript_ajax) {print '<td align="left" width="80"><a onClick="checkAll()">'.$langs->trans("All").'</a> / <a onClick="checkNone()">'.$langs->trans("None").'</a></td>';}
                else {print '	<td align="left" width="80">'.$langs->trans('Sel.').'</td>';}
                 * 
                 */
                print "</tr>\n";

		if ($num > 0)
		{
			$var=True;
			$total_ht=0;
			$total_ttc=0;
			$total_paid=0;
                        $total_topay= 0;
                        $fact_ids= "";
                        $skipped_count= 0;

			while ($i < $num)
			{
				$objp = $db->fetch_object($resql);
                                // dol_syslog(var_export($objp, true));

                                // A QR-bill is paid according to its creditor account + reference (see
                                // Swisspaymentspayh::createDTA). Mirror what that will accept so a bill is
                                // flagged here instead of aborting the file export:
                                //  - QR-IBAN (CH/LI, '3' at pos 5)  -> requires a valid QRR (numeric, <=27
                                //    digits, modulo-10 check digit) [BankCreditTransferWithQRR]
                                //  - normal CH/LI IBAN + SCOR (RF..) -> [BankCreditTransferWithCreditorReference]
                                //  - normal CH/LI IBAN + no reference -> plain [BankCreditTransfer]
                                // The creditor agent (IID) is derived from the IBAN, so a CH/LI IBAN is required.
                                $isQRBill= ($objp->esrpartynr == "QRBILL");
                                $esrline= trim((string) $objp->esrline);
                                $validQRR= preg_match('/^[0-9]{1,27}$/', $esrline) && isValidCheckDigit($esrline);
                                // Prefer the IBAN stored with this bill (mirrors Swisspaymentspayh::createDTA);
                                // fall back to the supplier's default RIB for legacy bills without one.
                                // societe_rib.iban_prefix is stored encrypted on Dolibarr 18+ -> decrypt it.
                                $creditorIban= trim((string) $objp->billiban) !== '' ? $objp->billiban : swisspayments_decrypt($objp->iban_prefix);
                                $qrIban= strtoupper(str_replace(' ', '', (string) $creditorIban));
                                $isQRIBAN= preg_match('/^(CH|LI)[0-9]{2}3/', $qrIban);
                                $isChLiIban= preg_match('/^(CH|LI)[0-9]{2}/', $qrIban);
                                $isScorRef= isValidScor($esrline);   // RF + valid ISO 11649 mod-97 check digit
                                $qrReason= '';   // '' => payable; otherwise a reason code for the message
                                if ($isQRBill)
                                {
                                    if (!$isChLiIban)      $qrReason= 'noiban';   // no CH/LI creditor IBAN
                                    else if ($isQRIBAN)   { if (!$validQRR) $qrReason= 'qrr'; }   // QR-IBAN needs QRR
                                    else if (!($isScorRef || $esrline === '')) $qrReason= 'ref';  // normal IBAN: SCOR or none
                                    $canPayInfo= ($qrReason === '');
                                }
                                else
                                {
                                    $canPayInfo= !empty($objp->esrpartynr) || (!empty($objp->iban_prefix) && !empty($objp->bic));
                                }
                                // The creditor address is emitted as a structured address
                                // (Swisspaymentspayh::createDTA / StructuredPostalAddress), which requires a
                                // non-empty post code and town or createDTA throws and aborts the whole file.
                                // Require them here so such a bill is flagged instead of breaking the export.
                                $hasAddress= (trim((string) $objp->zip) !== '') && (trim((string) $objp->town) !== '');
                                $canPay= $canPayInfo && $hasAddress;
                                if (!$canPay)
                                {
                                    $skipped_count++;
                                }
                                if (strlen($fact_ids) > 0)
                                {
                                    $fact_ids.= ";";
                                }
                                $fact_ids.= $objp->facid;
                                
				$var=!$var;

				print "<tr ".$bc[$var].">";
				$classname = "impayee";

				print '<td class="nowrap">';
				$facturestatic->id=$objp->facid;
				$facturestatic->ref=$objp->ref;
				print $facturestatic->getNomUrl(1);
				print "</td>\n";

				print '<td class="nowrap">'.dol_trunc($objp->ref_supplier,12).'</td>';

				print '<td class="nowrap" align="center">'.dol_print_date($db->jdate($objp->df),'day')."</td>\n";
				print '<td class="nowrap" align="center">'.dol_print_date($db->jdate($objp->datelimite),'day');
				if ($objp->datelimite && $db->jdate($objp->datelimite) < ($now - $conf->facture->fournisseur->warning_delay) && ! $objp->paye && $objp->fk_statut == 1) print img_warning($langs->trans("Late"));
                                print "<input type=\"hidden\" name='datelimite_" . $objp->facid . "' value='" .$db->jdate($objp->datelimite). "' >";
				print "</td>\n";

				print '<td>';
				$companystatic->id=$objp->socid;
				$companystatic->name=$objp->name;
				print $companystatic->getNomUrl(1,'supplier',32);
				print '</td>';

				print "<td align=\"right\">".price($objp->total_ht)."</td>";
				print "<td align=\"right\">".price($objp->total_ttc)."</td>";
				print "<td align=\"right\">".price($objp->am)."</td>";
				print "<td align=\"right\">".price($objp->stilltopay)."</td>";
				print "<td align=\"right\">";
                                if ($canPay)
                                {
                                    print "<input type='text' value=\"".price($objp->stilltopay)."\" name='amount_" . $objp->facid . "' size='8'>";
                                    print "<input type='hidden' name='socid_" . $objp->facid ."' value='". $objp->socid."' >";
                                }
                                else if ($isQRBill && $qrReason == 'qrr')
                                {
                                    print $langs->trans("SwpInvalidQrRef");
                                    print img_warning("QR reference is invalid");
                                }
                                else if ($isQRBill && $qrReason == 'noiban')
                                {
                                    print $langs->trans("SwpInvalidOrMissingIban");
                                    print img_warning("A valid CH/LI creditor IBAN is required");
                                }
                                else if ($isQRBill && $qrReason == 'ref')
                                {
                                    print $langs->trans("SwpInvalidRefForIban");
                                    print img_warning("A normal IBAN needs a SCOR (RF) reference or none");
                                }
                                else if (!$canPayInfo)
                                {
                                    print $langs->trans("SwpMissingPaymentInfo");
                                    print img_warning($langs->trans("SwpEsrLineOrIban"));
                                }
                                else
                                {
                                    // Payment info is fine but the structured address is incomplete.
                                    print $langs->trans("SwpIncompleteAddress");
                                    print img_warning("Postal code and town are required for the structured address");
                                }
                                print "</td>";

				// Show invoice status
				print '<td align="right" class="nowrap">';
				print $facturestatic->LibStatut($objp->paye,$objp->fk_statut,5,$objp->am);
				print '</td>';
                                /*
                                print '<td>';
                                if ($objp->stilltopay > 0)
                                {
                                    print '<input name="factures[]" class="checkElement" value='.$objp->facid.' type="checkbox" onclick="recalculeMontant(this, '.$objp->stilltopay.')"/>';
                                }
                                print '</td>';
                                 * 
                                 */

				print "</tr>\n";
				$total_ht+=$objp->total_ht;
				$total_ttc+=$objp->total_ttc;
				$total_paid+=$objp->am;
                                $total_topay+= $objp->stilltopay;

				$i++;
			}

			print '<tr class="liste_total">';
			print "<td colspan=\"5\" align=\"left\">".$langs->trans("Total").": </td>";
			print "<td align=\"right\"><b>".price($total_ht)."</b></td>";
			print "<td align=\"right\"><b>".price($total_ttc)."</b></td>";
			print "<td align=\"right\"><b>".price($total_paid)."</b></td>";
			print "<td align=\"right\"><b>".price($total_topay)."</b></td>";
			print '<td align="center">&nbsp;</td>';
			print '<td align="center">&nbsp;</td>';
			print "</tr>\n";
		}

		print "</table>";

                print '<br/>';
                print '<div style="text-align:right;">';
                
                //print '<span id="selectedAmount" style="display:none">0.00</span><br/>';
                //print '<span id="selectedAmountHuman">0.00</span>';
                //print ' / <b><span id="totalAmount">'.$total_topay.'</span> HT</b>';
                print '</div>';

                if ($num > 0 ) {

                    print '<table class="border" width="100%">';

                    print '<tr class="liste_titre"><td colspan="3">'.$langs->trans('Payment').'</td>';
                    print '<tr><td >'.$langs->trans('SwpPaymentDate').'</td><td>';
                    $form->select_date('','re',0, 0,1,"",1,1);
                    print $langs->trans('SwpEmptyMeansDueDate').'</td>';
                    print '<td>'.$langs->trans('Comments').'</td></tr>';
                    print '<tr><td class="fieldrequired">'.$langs->trans('PaymentMode').'</td><td>';
                    $form->select_types_paiements(empty($_POST['paiementid'])?'2':$_POST['paiementid'],'paiementid');
                    print '</td>';
                    print '<td rowspan="3" valign="top">';
                    print '<textarea name="comment" wrap="soft" cols="60" rows="'.ROWS_3.'">'.(empty($_POST['comment'])?'':dol_escape_htmltag($_POST['comment'])).'</textarea></td></tr>';
                    print '<tr><td>'.$langs->trans('Numero').'</td><td><input name="num_paiement" type="text" value="'.(empty($_POST['num_paiement'])?date('Y-m-d-H:i'):dol_escape_htmltag($_POST['num_paiement'])).'"></td></tr>';
                    if (swisspayments_mod_enabled('banque'))
                    {
                        print '<tr><td class="fieldrequired">'.$langs->trans('Account').'</td><td>';
                        $form->select_comptes(empty($accountid)?'1':$accountid,'accountid',0,'',2);
                        print '</td></tr>';
                    }
                    else
                    {
                        print '<tr><td colspan="2">&nbsp;</td></tr>';
                    }
                    print '</table>';

                    if ($skipped_count > 0)
                    {
                        print '<div class="warning">';
                        print img_warning();
                        print ' '.$langs->trans('SwpSkippedInfo', $skipped_count, $num);
                        print '</div>';
                    }

                    print '	<div class="tabsAction">';
                    // print $langs->trans('DateInvoice'). ' : ';
                    print ' <input style="margin-left:20px" type="submit" class="butAction" name="createDTAPay" value="'.dol_escape_htmltag($langs->trans('SwpCreatePaymentFile')).'">';
                    print ' <input type="hidden" value="' . $fact_ids . '" name="factures" >';
                    print '	</div>';
                }

		print '</form>';

		$db->free($resql);
	}
	else
	{
		dol_print_error($db);
	}

}

// End of page
$db->close();
llxFooter();
