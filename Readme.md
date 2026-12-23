# Module PayZen pour Thelia

Ce module permet d'intégrer dans votre boutique le système de paiement PayZen de la société Lyra Networks.
 
## Paiement par carte bancaire

Le paiement est réalisé via le formulaire de saisie des informations de carte bancaire PayZen qui est intégré à votre boutique.
Vos clients ne sortent pas du site pour payer leurs achats.
Le formulaire de saisie est intégralement géré par PayZen, les données de carte bancaires ne sont pas stockées ou manipulées 
par le module. Une certification PCI-DSS n'est pas nécessaire.

Vous pouvez choisir d'afficher le formulaire de paiement dans une pop-in sur la page de récapitulation de la commande, 
il n'est alors pas nécessaire de passer à une nouvelle page pour payer la commande.

## Portefeuilles : Apple Pay, Google Pay

Le formulaire de paiement se présente sous deux formes, au choix dans la configuration du module :

- **Formulaire carte bancaire** : l'acheteur saisit les informations de sa carte. C'est le comportement par défaut.
- **SmartForm** : la plateforme PayZen affiche tous les moyens de paiement activés sur votre contrat, la carte
  et les portefeuilles comme Apple Pay ou Google Pay. Vous pouvez déplier les champs carte par défaut, les autres
  moyens de paiement étant alors listés en dessous.

Les portefeuilles n'apparaissent que dans le SmartForm : le formulaire carte bancaire ne les affiche jamais, même
si le contrat correspondant est actif. Le SmartForm demande la page de paiement dédiée, il ne s'affiche pas dans
la pop-in.

La configuration du module liste les moyens de paiement activés sur votre contrat, tels que la plateforme les
annonce, et permet d'en désactiver un sans toucher au contrat : utile le temps d'une panne, par exemple. La liste
est relue à chaque affichage de la page de configuration.

### Prérequis

- Le contrat du moyen de paiement doit être activé sur votre boutique PayZen, en test comme en production.
  Un contrat associé mais inactif se traduit par un moyen de paiement absent du formulaire, et par une erreur
  `PSP_610 / NO_ACCEPTANCE_AGREEMENT_AVAILABLE` si vous le forcez dans la liste des moyens proposés.
- Apple Pay demande en production que chaque domaine servant la boutique soit déclaré dans le Back Office Expert
  et serve le fichier de validation Apple sous `.well-known/apple-developer-merchantid-domain-association`,
  en HTTPS et sans authentification. En mode test, Apple Pay s'affiche depuis n'importe quel navigateur.

## Paiement en 1-clic

Le module supporte le paiement en un clic (ou paiement par alias / token). Cette option reste compatible avec
le SmartForm et ses portefeuilles. Lors de chaque paiement, vos clients ont
la possibilité d'enregistrer leurs informations de carte bancaire. Lors des achats suivants, ils n'auront alors plus
besoin de les saisir : le formulaire de paiement s'ouvre sur la carte enregistrée, le client y confirme le paiement
(la banque peut demander une authentification 3-D Secure).
Les informations de paiement sont enregistrées par PayZen, et ne sont jamais stockées ou manipulées par le module, une
certification PCI-DSS n'est pas nécessaire.

Les clients peuvent demander à tout moment la suppression des informations de paiement enregistrées, depuis leur compte
client, ou au moment de payer leur commande.

Avec le formulaire SmartForm, l'enregistrement de la carte n'est pas proposé : PayZen retire Apple Pay et Google Pay
d'un formulaire qui demande un enregistrement. Un client qui a déjà enregistré sa carte continue de payer avec elle.

Le formulaire s'ouvre sur la carte que le client a choisie sur son panier, quel que soit le moyen par lequel il est demandé :
la page de paiement du module, ou un thème qui affiche les champs de carte dans sa propre étape (`CardFormProvider::forOrder()`
sans carte la lit sur le panier de la commande). Une carte non choisie n'est jamais envoyée. Le plafond horaire de paiements
avec une carte enregistrée est dépensé par le cœur au moment de payer, une fois par paiement : ouvrir le formulaire ne dépense
rien, et un client qui a dépensé son plafond reçoit un formulaire de carte neuve.

### Une carte, un contrat

PayZen crée le jeton sur le contrat de l'unité de vente de la commande payée, et il n'est valable que sur ce contrat. Chaque
carte est donc rattachée à l'unité de vente de la commande qui l'a enregistrée (table `payzen_embedded_stored_method_contract`,
`sale_unit_id` vide pour le contrat national) : elle n'est proposée au checkout, utilisée pour payer et annulée (`Token/Cancel`)
que sur ce contrat, et jamais sur un autre. Une carte
nationale ne paie que les commandes nationales. Une carte d'une autre unité est retirée des cartes proposées au checkout, et
refusée (422) si elle arrive tout de même au paiement. Une carte sans rattachement (écriture échouée) ne paie nulle part et
s'annule sur le contrat national. La mise à jour 3.6.0 rattache au contrat national toutes les cartes du module, celles de
l'ancienne table comprises : l'ancienne table ne retenait pas l'unité de vente.

**Limite : une carte = un contrat.** Une carte enregistrée avant 3.6.0 sur le contrat propre d'une unité de vente est donc
mal rattachée : PayZen ne connaît pas son jeton sur le contrat national et la refuse. Le client doit la saisir de nouveau.
Quand un client oublie l'ancienne, un refus `PSP_1047` (« Alias déjà annulé ») vaut succès : la carte est retirée de la
boutique. Tout autre refus est suivi d'une lecture du jeton (`Token/Get`) : jeton déjà annulé (date d'annulation), la carte
est retirée ; dans tout autre cas, un jeton introuvable ou invalide compris (`PSP_1048`, `PSP_030`, `PSP_1049`, `PSP_031`,
`PSP_558`), elle reste jusqu'à son annulation depuis le back-office PayZen : un alias inconnu sur ce contrat peut exister
sur un autre.

### Après la mise à jour vers 3.6.0

Les cartes enregistrées avant la 3.6.0 sont déplacées vers les moyens de paiement de la boutique, sauf celles des
invités et des comptes anonymisés : PayZen les détient encore, et la mise à jour ne les annule pas (elle ne fait aucun
appel à PayZen). Elle écrit dans le journal le nombre de cartes à annuler. Pour les annuler chez PayZen, lancez :

```
php Thelia payzen-embedded:legacy-tokens:cancel
```

La commande annule au plus `--limit` cartes par exécution (50 par défaut), supprime la ligne de chaque carte annulée,
garde celle des cartes que PayZen n'a pas annulées, et affiche les comptes annulées et en échec, `Remaining` (toutes les
lignes restantes, cartes refusées par PayZen comprises : il n'atteint pas 0 tant que PayZen en refuse une), la dernière
ligne traitée et le nombre de lignes après elle. Après un échec, elle affiche la commande suivante avec
`--after-id <dernière ligne>` : relancez-la ainsi, ou planifiez-la en cron, jusqu'à ce qu'il ne reste plus de ligne après
la dernière traitée. Les cartes qui restent sont celles que PayZen refuse : à voir dans le back-office PayZen.
Limite : un client supprimé avant la mise à jour emporte sa ligne, et sa carte reste active chez PayZen.

## Historique des transactions

L'historique des transactions PayZen est disponible pour chaque commande sur le détail de la commande dans le 
back-office.

Un historique de toutes les transactions PayZen effectuées par un client est disponible sur la fiche client dans le 
back-office.

## Autorisation puis capture

Lorsque le module est configuré pour une validation manuelle des transactions (« Validation du paiement » : manuel),
le paiement est seulement autorisé : PayZen réserve le montant, et la boutique le capture plus tard. Le module suit
alors le contrat de capture différée de Thelia (Thelia 3.4 ou plus) :

- l'autorisation est écrite dans le journal de paiement de la commande, qui passe « En attente de capture » au lieu de
  « Payée » ;
- la capture, totale ou partielle, se fait depuis le bloc de paiement de la fiche commande (droit « Capture des
  paiements ») ou par l'API d'administration de Thelia. PayZen ne prend qu'une capture par autorisation : capturer
  moins que le montant autorisé libère le reste, que le journal note comme annulé ;
- la capture est confirmée par la notification de PayZen, qui fait passer la commande en « Payée » ;
- annuler la commande libère l'autorisation chez PayZen tant qu'aucune capture n'est demandée ; une fois la capture
  demandée et en attente de remise, la commande ne s'annule pas (la capture partirait quand même) : elle se rembourse une
  fois la capture prise ; une autorisation annulée ou expirée chez PayZen est notée dans le journal, et une capture
  encore en attente est alors notée en échec ;
- un paiement refusé est noté dans le journal avec le code et le message de la banque.

Sur la fiche commande, le formulaire du module ne permet plus alors que de définir la date de remise en banque, et plus
du tout une fois une capture demandée : le montant et la validation passent par la capture de Thelia. L'évènement de
mise à jour des transactions, utilisé par les modules hôtes (débit à l'expédition), passe lui aussi par la capture de
Thelia quand il demande la validation (`manualValidation` à false) : le journal l'écrit, le droit « Capture des
paiements » est demandé à l'administrateur qui agit, et une seconde capture répond `PAYMENT_STATUS_ERROR`. Sans
validation, il ne fait que déplacer la date de capture.

Une commande garde le mode dans lequel elle a été payée, lu sur son journal et sur la transaction : une commande
autorisée d'abord se capture et se libère depuis Thelia même après un changement du mode de validation.

Avec une validation automatique, la commande est toujours payée dès l'autorisation, et Thelia écrit une ligne
de capture dans son journal. Le formulaire de mise à jour ne baisse plus le montant une fois cette capture au journal :
la différence se rembourse depuis Thelia.

Un module hôte qui demande la validation par l'évènement de mise à jour hors du back-office (tâche planifiée, route
à lui) vérifie lui-même le droit « Capture des paiements » : sans administrateur dans la requête `/admin`, le module ne
peut pas le demander.

### Evènement de mise à jour des transactions

Le module propose un event qui permet de réaliser cette opération programmatiquement, depuis un module de picking par
exemple :

Nom de l'évènement : `PayZenEmbedded::TRANSACTION_UPDATE_EVENT`

L'action event `\PayZenEmbedded\Event\TransactionUpdateEvent` permet de définir :

- l'ID ($orderId) de la commande concernée,
- le nouveau montant ($amount) de la transaction
- la date de capture requise ($expectedCaptureDate)
- le mode de validation de la transaction ($manualValidation - true/false)

Une fois dispatché, l'event retourne à travers $paymentStatus le statut de l'opération, qui est une des constantes
LyraClientWrapper::PAYMENT_STATUS_* :

- PAYMENT_STATUS_PAID : la transaction est terminée, et la commande est payée.
- PAYMENT_STATUS_NOT_PAID : la transaction est terminée, et la commande n'a pas été payée.
- PAYMENT_STATUS_IN_PROGRESS : la transaction est en cours, et peut être modifiée si nécessaire.
- PAYMENT_STATUS_ERROR : l'opération de modification a échoué, généralement parce que la transaction est terminée ou
expirée.

## Annulation et remboursement depuis le back-office

Sur la page de détail d'une commande payée, l'administrateur peut rendre au client tout ou partie de ce qu'il a payé.
Le module s'en remet à PayZen pour choisir l'opération :

- une transaction non encore remise en banque est annulée, en totalité ;
- une transaction remise en banque fait l'objet d'un remboursement, total ou partiel. Plusieurs remboursements partiels
  sont possibles, jusqu'au montant payé.

La commande passe au statut « remboursée » quand PayZen a confirmé chaque remboursement et qu'il ne reste rien à rembourser, au statut « annulée » quand la
transaction a été annulée, et reste inchangée après un remboursement partiel. Chaque remboursement apparaît dans
l'historique des transactions, avec un montant négatif.

### Remboursement depuis Thelia

Le module exige Thelia 3.5 : il suit le contrat de remboursement de Thelia. Le dialogue de remboursement du bloc de
paiement de la fiche commande de Thelia (droit « Remboursement du paiement d'une commande ») rend l'argent par PayZen,
avec le même appel que le formulaire du module (`Transaction/CancelOrRefund`), le motif et le commentaire du marchand
étant inscrits sur le remboursement dans le Back Office PayZen. Un paiement que PayZen n'a pas encore remis en banque
est annulé en totalité : le dialogue de Thelia ne propose alors que le montant total.

Le remboursement est noté dans le journal de paiement de Thelia sous la référence de la transaction de remboursement
PayZen ; un remboursement que PayZen traite encore est soldé par sa notification. Un remboursement fait depuis le
back-office PayZen, ou refusé par PayZen, y est noté par la notification, ou par l'actualisation de l'historique si
la notification s'est perdue, quel que soit le mode de validation. Le
formulaire de remboursement du module, sur la même fiche, reste un chemin à part : il exige lui aussi le droit de
remboursement de Thelia, n'est proposé qu'aux administrateurs qui l'ont, et informe le journal dès la réponse de PayZen.
Annuler une autorisation depuis ce formulaire ne rembourse rien : c'est le droit « Capture des paiements » qui est
demandé, et le journal note une libération.

### Évènement de remboursement

Nom de l'évènement : `PayzenEmbedded::TRANSACTION_REFUND_EVENT`

L'action event `\PayzenEmbedded\Event\TransactionRefundEvent` reçoit :

- l'ID ($orderId) de la commande concernée,
- le montant ($amount) à rembourser, dans la plus petite unité de la devise (1250 pour 12,50 EUR),
- un motif ($comment) facultatif, inscrit sur le remboursement dans le Back Office PayZen,
- l'ID ($adminId) facultatif de l'administrateur, conservé sur la ligne d'historique,
- le montant ($expectedRefundedAmount) facultatif déjà remboursé tel que l'appelant l'a vu, dans la plus petite
  unité : si la plateforme en connaît un autre, la demande est refusée, pour ne jamais redemander un remboursement
  que l'appelant n'a pas vu.

Une fois dispatché, l'event retourne à travers `getOutcome()` ce que PayZen a fait, une des valeurs de
`\PayzenEmbedded\LyraClient\RefundOutcome` : `Cancelled`, `Refunded`, `PartiallyRefunded` ou `Pending`. Un montant
hors limites ou un refus de la plateforme lève une `TheliaProcessException` ; une demande restée sans réponse lève une
`RefundOutcomeUnknownException`, et la tentative suivante commence par relire la plateforme.

### Statut et stock

Le module passe la commande en « Remboursée » quand la plateforme a confirmé des remboursements qui couvrent le paiement, et en « Annulée » quand la transaction a été annulée avant sa remise en banque. Ces statuts ont l'effet que le cœur Thelia leur donne sur le stock : une commande payée qui passe en remboursée remet ses produits en stock, y compris quand ce sont des gestes commerciaux qui atteignent le total. Une commande dont un autre paiement est encore encaissé (paiement en double) n'est pas passée en remboursée.

### Verrou et instances multiples

Un remboursement, une mise à jour de l'historique ou une modification de la transaction (la remise en banque après
préparation, par exemple) verrouille la commande le temps des appels à PayZen : la modification attend la fin du
remboursement (15 secondes au plus, puis elle échoue : le module hôte qui a demandé la capture décide alors du statut de
la commande, et la capture se rejoue une fois le remboursement terminé), les deux autres refusent. Le verrou passe par le composant `lock` de
Symfony : avec le magasin par défaut (`LOCK_DSN=semaphore` ou `flock`), il ne vaut que pour un serveur. Une boutique
servie par plusieurs serveurs doit configurer un magasin partagé (`LOCK_DSN=redis://…` ou `pdo`).

Chaque paiement porte en `metadata` un marqueur de la boutique (empreinte de l'URL du site et de l'identifiant
PayZen). Ce que la plateforme liste (`Order/Get`) sans ce marqueur n'est rattaché à une commande que s'il s'agit de
sa transaction connue, ou d'un remboursement de celle-ci ; ce qu'elle notifie sans marqueur est accepté pour un
paiement (il précède le marqueur) et, pour un remboursement, seulement s'il porte sur la transaction de la
commande : deux boutiques sur un même contrat, ou deux environnements dans l'espace TEST, produisent les mêmes
références de commande. Une notification pour une commande payée avec un autre module est ignorée.

Le marqueur change avec l'URL du site : ne pas modifier l'URL de la boutique tant que des paiements sont en cours, leurs
notifications seraient ignorées. Le bouton « Mettre l'historique à jour » de la fiche commande, proposé avec ou sans
historique, relit la liste des transactions de la commande chez PayZen (`Order/Get`) et enregistre ce qu'elle contient,
remboursements et annulations faits depuis le Back Office PayZen compris. La commande passe « remboursée » quand chaque
remboursement est confirmé et qu'il ne reste rien à rembourser ; une annulation faite depuis le Back Office PayZen
apparaît dans l'historique et laisse le statut de la commande à la boutique.

## Un contrat PayZen par point de vente

Sur une boutique qui vend depuis plusieurs points de vente (Thelia qui connaît les points de vente), chaque point de vente peut être payé
sur son propre contrat PayZen. La page de configuration du module propose, sous le formulaire national, un sélecteur de
point de vente : identifiant de la boutique, mode, URL du web service, mots de passe et clés (test et production). Le
contrat d'un point de vente est complet ou n'est pas utilisé : le mode, l'identifiant de la boutique, le mot de passe et
les clés de l'espace (test ou production) de ce mode sont lus sur le point de vente et nulle part ailleurs. À un point de
vente auquel il en manque un, PayZen n'est pas proposé, et rien n'y est payé, notifié, remboursé ni modifié : le contrat
national ne le complète jamais, même clé par clé. Seule l'URL du web service, adresse de la plateforme, peut reprendre la
valeur nationale. Le sélecteur signale un contrat incomplet et la liste de ce qui manque. Une boutique sans point de vente
fonctionne comme avant. Les mots de passe et les clés ne sont jamais réaffichés : champ vide = valeur conservée, case
« Supprimer cette valeur » = valeur du point de vente supprimée.

Le paiement, la notification, le remboursement, la modification et l'historique d'une commande utilisent le contrat du
point de vente où elle a été passée. La notification est authentifiée en deux temps : la référence de commande qu'elle
annonce ne sert qu'à retrouver la commande, donc son contrat, puis la signature est vérifiée avec le mot de passe REST de
ce contrat et aucun autre. Une notification signée avec la clé d'un autre contrat est refusée.

Sur un Thelia qui ne connaît pas les points de vente, le module n'affiche pas cette section et garde sa configuration
unique.

## Installation

Vous pouvez installer ce module avec Composer :

```
composer require thelia/payzen-embedded-module:~1.0
```

Si vous ne pouvez pas utiliser Composer, il existe une version autonome du module qui embarque les dépendances nécessaires. 
Choisissez la branche "standalone" pour télécharger cette version et l'installer sur votre Thelia depuis le back-office,
ou par FTP.

## Utilisation

Pour utiliser le module PayZen, vous devez tout d'abord le configurer. Pour ce faire, rendez-vous dans votre back-office,
onglet Modules, et activez le module PayZen. Cliquez ensuite sur "Configurer" sur la ligne du module, et renseignez les
informations requises, que vous trouverez dans votre outil de gestion de caisse PayZen -&gt; Paramétrage -&gt; Boutiques
-&gt; *votre boutique*

Lors de la phase de test, vous pouvez définir les adresses IP qui seront autorisées à utiliser le module en front-office, 
afin de ne pas laisser vos clients payer leur commandes avec PayZen pendant la phase de test. Une fois le module en production,
vous pouvez aussi restreindre les IP autorisées à payer avec le module avec le mode "Production restreinte".

## URL de retour

Pour que vos commandes passent automatiquement au statut payé lorsque vos clients ont payé leurs commandes, vous devez
renseigner une **URL de retour** dans votre outils de gestion de caisse PayZen.

Cette adresse est formée de la manière suivante: `https://www.votresite.com/payzen-embedded/ipn-callback`
Par exemple, pour le site `thelia.net`, l'adresse en mode test et en mode production serait: `https://www.thelia.net/payzen-embedded/ipn-callback`. 

Vous trouverez l'adresse exacte à utiliser dans votre back-office Thelia, sur la page de configuration du module PayZen.

Pour mettre en place cette URL de retour rendez-vous dans votre outil de gestion de caisse PayZen -&gt; Paramétrage -&gt;
Boutiques -&gt; *votre boutique*, et copier/collez votre URL de retour dans les champs "*URL de retour de la boutique en mode test*" 
et "*URL de retour de la boutique en mode production*".

## Intégration en front-office

L'essentiel de l'intégration est réalisée via les hooks. Le module définit cependant une page de paiement spécifique, qui permet 
l'affichage du formulaire embarqué: `PayZenEmbedded/templates/frontOffice/default/payzen-embedded/embedded-payment-page.html`

Vous pouvez mettre cette page aux couleurs de votre template spécifique si nécessaire. Si vous utilisez le formulaire en
pop-in, cette page ne sera pas utilisée.

---

# PayZen module for Thelia

This module allows you to integrate Lyra Networks PayZen payment system in your shop.
 
## Payment by credit card

Payment is made via the PayZen credit card information form which is integrated into your shop.
Your customers do not leave the site to pay their purchases.
The entry form is fully managed by PayZen, the credit card data is not stored or manipulated
by the module. PCI-DSS certification is not required.

## One-click payment

The module supports one-click payment (or payment by alias / token). For each payment, your customers can
register their credit card information. In subsequent purchases, they will no longer have
to type them again: the payment form opens on the registered card, the customer confirms the payment there
(the bank may ask for a 3-D Secure authentication).
Payment information is saved by PayZen, and is never stored or manipulated by the module, a
PCI-DSS certification is not required.

Customers may request at any time the removal of the registered payment information from their account
customer page, or before paying an order.

With the SmartForm, the card registration is not offered: PayZen leaves Apple Pay and Google Pay out of a form that
asks for a registration. A customer who already registered a card keeps paying with it.

The cards are payment methods of the shop (Thelia 3.3.0 and later): the customer chooses one at the checkout, or a
new card, and forgets them from their account. Forgetting a card cancels it at PayZen. Nothing but the token PayZen
handed back, a label ("Visa •••• 4242") and the expiry is kept by the shop. The cards registered before 3.6.0 are
moved to the payment methods of the shop by the update, with a generic label.

When instant means (a gift card, a credit note) paid part of an order, PayZen charges only what is left.

The form opens on the card the customer chose on their cart, whichever way it is asked for: the module's payment page, or a
theme that shows the card fields in its own step (`CardFormProvider::forOrder()` without a card reads it from the cart of the
order). A card that was not chosen is never sent. The hourly allowance of payments with a stored card is spent by the core
when it pays, once per payment: opening the form spends nothing, and a customer who spent the allowance gets a new card form.

### One card, one contract

PayZen creates the token on the contract of the sale unit of the order that is paid, and it is only good on that contract.
Each card is therefore tied to the sale unit of the order that registered it (table `payzen_embedded_stored_method_contract`,
`sale_unit_id` empty for the national contract): it is offered at the checkout, paid with and cancelled (`Token/Cancel`)
on that contract only, never on another. A
national card pays national orders only. A card of another sale unit is left out of the cards offered at the checkout, and
refused (422) when it still reaches the payment. A card with no link (a failed write) pays nowhere and is cancelled on the
national contract. The update to 3.6.0 ties every card of the module to the national contract, those of the old table
included: the old table did not keep the sale unit.

**Limit: one card, one contract.** A card registered before 3.6.0 on the own contract of a sale unit is therefore tied to
the wrong contract: PayZen does not know its token on the national contract and refuses it. The customer has to enter the
card again. When a customer forgets the old one, a refusal with `PSP_1047` ("Alias already cancelled") counts as a success:
the card is dropped from the shop. Any other refusal is followed by a read of the token (`Token/Get`): a token already
cancelled (a cancellation date) is dropped; in any other case, a token not found or invalid included (`PSP_1048`,
`PSP_030`, `PSP_1049`, `PSP_031`, `PSP_558`), the card stays until it is cancelled from the PayZen back office: an alias
unknown on this contract may exist on another one.

### After the update to 3.6.0

The cards registered before 3.6.0 are moved to the payment methods of the shop, except those of guests and anonymized
accounts: PayZen still holds them, and the update does not cancel them (it makes no call to PayZen). It logs how many
cards wait to be cancelled. To cancel them at PayZen, run:

```
php Thelia payzen-embedded:legacy-tokens:cancel
```

The command cancels at most `--limit` cards per run (50 by default), drops the row of each card cancelled, keeps the
row of the cards PayZen did not cancel, and prints the cancelled and failed counts, `Remaining` (every row left, the
cards PayZen refused included: it does not reach 0 while PayZen refuses one), the last row tried and the number of rows
after it. After a failure it prints the next command with `--after-id <last row>`: run it that way, or schedule it as a
cron job, until no row is left after the last one tried. The cards that stay are the ones PayZen refuses: look at them
in the PayZen back office.
Limit: a customer deleted before the update takes their row with them, and their card stays active at PayZen.

## Transaction History

The PayZen transaction history is available for each order on the order detail page in the
back office.

A history of all PayZen transactions made by a customer is available on the customer page in the
back office.

## Authorize, then capture

When the module is configured for manual validation of transactions ("Payment validation": manual), the payment is
only authorized: PayZen holds the amount, and the shop captures it later. The module then follows Thelia's deferred
capture contract (Thelia 3.4 or later):

- the authorization is written to the payment journal of the order, which moves to "Awaiting capture" instead of
  "Paid";
- the capture, in full or in part, is made from the payment card of the order page (right "Order payment capture") or
  through Thelia's admin API. PayZen takes a single capture per authorization: capturing less than the authorized
  amount releases the rest, which the journal records as released;
- the capture is confirmed by PayZen's notification, which moves the order to "Paid";
- cancelling the order releases the authorization at PayZen as long as no capture was asked; once a capture waits for
  its remittance the order is not cancelled (the capture would go through all the same): it is refunded once the
  capture is taken; an authorization cancelled or expired at PayZen is recorded in the journal, and a capture still
  waiting is then recorded as failed;
- a refused payment is recorded in the journal with the bank's code and message.

On the order page, the module's form then only sets the date of bank receipt, and no longer once a capture was asked:
the amount and the validation go through Thelia's capture. The transaction update event, used by host modules
(capture after shipping), goes through Thelia's capture too when it asks to validate (`manualValidation` false): the
journal records it, the administrator acting needs the "Order payment capture" right, and PayZen takes a single
capture per authorization, so a second one answers `PAYMENT_STATUS_ERROR`. Without validation it only moves the
capture date.

An order keeps the mode it was paid in, read on its journal and on the transaction: an order authorized first is
captured and released from Thelia even after the validation mode is changed.

With automatic validation, the order is still paid on the authorization, and Thelia writes a capture line
in its journal. The update form no longer lowers the amount once that capture is in the journal: the difference is
given back from Thelia.

A host module asking for the validation through the update event outside the back office (a scheduled task, a route
of its own) checks the "Order payment capture" right itself: without an administrator in an `/admin` request, the
module cannot ask for it.

### Transaction update event

The module includes an event to programmatically update a transaction, from a picking module for
example:

Event Name: `PayZenEmbedded::TRANSACTION_UPDATE_EVENT`

The event `\PayZenEmbedded\Event\TransactionUpdateEvent` contazins the following information :

- the ID ($orderId) of the command concerned,
- the new amount ($amount) of the transaction
- the required capture date ($expectedCaptureDate)
- the validation mode of the transaction ($manualValidation - true / false)

Once dispatched, the event returns in $paymentStatus the status of the transaction, which is one of the constants
`LyraClientWrapper::PAYMENT_STATUS_ *`:

- `PAYMENT_STATUS_PAID`: the transaction is complete, and the order is paid.
- `PAYMENT_STATUS_NOT_PAID`: the transaction is complete, and the order has not been paid.
- `PAYMENT_STATUS_IN_PROGRESS`: the transaction is in progress, and can be modified if necessary.
- `PAYMENT_STATUS_ERROR`: The change operation failed, usually because the transaction is complete or
expired.

## Cancel or refund from the back-office

On the page of a paid order, the administrator can give the customer back all or part of what they paid. The module
lets PayZen choose the operation:

- a transaction not captured yet is cancelled, in full;
- a captured transaction gets a refund, in full or in part. Several partial refunds are possible, up to the amount
  paid.

The order moves to the refunded status once the platform confirmed every refund and nothing is left to refund, to the
cancelled status when the transaction was cancelled, and stays as it is after a partial or a pending refund. Each refund shows in the transaction history, with a negative
amount.

### Refund from Thelia

The module requires Thelia 3.5: it follows Thelia's refund contract. The refund dialog of the payment card of Thelia's
order page (right "Order payment refund") gives the money back through PayZen, with the same call as the module's form
(`Transaction/CancelOrRefund`); the merchant's reason and comment are written on the refund in the PayZen back-office.
A payment PayZen has not remitted yet is cancelled in full: Thelia's dialog then offers the whole amount alone.

The refund is written to Thelia's payment journal under the reference of PayZen's refund transaction; a refund PayZen is
still processing is settled by its notification. A refund made from the PayZen back-office, or refused by PayZen, is
written there by the notification, or by the history refresh when the notification was lost, whatever the validation mode. The module's own refund form, on the same page, stays
a path of its own: it needs Thelia's refund right too, is only offered to the administrators who hold it, and informs the
journal as soon as PayZen answers. Cancelling an authorization from that form gives nothing back: it needs the "Order
payment capture" right instead, and the journal records a release.

### Transaction refund event

Event name: `PayzenEmbedded::TRANSACTION_REFUND_EVENT`

The `\PayzenEmbedded\Event\TransactionRefundEvent` action event takes:

- the ID ($orderId) of the order,
- the amount ($amount) to refund, in the smallest unit of the currency (1250 for 12.50 EUR),
- an optional reason ($comment), written on the refund in the PayZen back-office,
- the optional ID ($adminId) of the administrator, kept on the history row,
- the optional amount ($expectedRefundedAmount) refunded so far as the caller saw it, in the smallest unit: the
  refund is refused when the platform knows another figure, so that a refund the caller did not see is never asked
  for again.

Once dispatched, `getOutcome()` tells what PayZen did, one of `\PayzenEmbedded\LyraClient\RefundOutcome`:
`Cancelled`, `Refunded`, `PartiallyRefunded` or `Pending`. An amount out of range or a refusal from the platform
raises a `TheliaProcessException`; a request left unanswered raises a `RefundOutcomeUnknownException`, and the next
attempt starts by reading the platform again.

### Status and stock

The module sets the order refunded once the platform confirmed refunds that cover the payment, and cancelled when the transaction was cancelled before its capture. These statuses have the stock effect the Thelia core gives them: a paid order moving to refunded puts its products back in stock, gestures of goodwill that add up to the total included. An order another payment of which is still held (a double payment) is not set refunded.

### Lock and multiple instances

A refund, a history refresh or a transaction update (the capture after picking, say) locks the order while the
platform is called: the update waits for a running refund (15 seconds at most, then it fails: the host module that
asked for the capture decides on the order status, and the capture is asked for again once the refund is over), the
two others refuse. The lock goes through Symfony's
`lock` component: with the
default store (`LOCK_DSN=semaphore` or `flock`) it holds one server. A shop served by several servers needs a shared
store (`LOCK_DSN=redis://…` or `pdo`).

Every payment carries a shop marker in its `metadata` (a fingerprint of the site URL and of the PayZen shop id).
What the platform lists (`Order/Get`) without that marker is tied to an order only when it is its known transaction,
or a refund of it; what it notifies without one is accepted for a payment (it precedes the marker) and, for a
refund, only when it gives money back on the order's own transaction: two shops on one contract, or two
environments in the TEST space, produce the same order references. A notification for an order paid with another
module is ignored.

The marker changes with the site URL: do not change the shop URL while payments are in progress, their notifications
would be ignored. The "Refresh history" button of the order page, offered with or without a history, reads the
platform's list of the order's transactions (`Order/Get`) and records what it holds, refunds and cancellations made from
the PayZen back-office included. The order moves to the refunded status once every refund is confirmed and nothing is
left to refund. A cancellation made from the PayZen back-office cancels the order while the history holds the
authorisation as running, as its notification does; one of a payment the history already holds as paid only shows in
the history, and leaves the order status to the shop.

## One PayZen contract per sale unit

On a shop that sells from several sale units (a Thelia that knows sale units), each sale unit can be paid on a PayZen contract of
its own. Under the national form, the module configuration page offers a sale unit selector: shop identifier, mode, web
service URL, passwords and keys (test and production). The contract of a sale unit is whole or unused: the mode, the
shop identifier, and the password and the keys of the space (test or production) of that mode are read from the sale unit
and from nowhere else. PayZen is not offered on a sale unit that lacks one of them, and nothing is paid, notified,
refunded or updated on it: the national contract never completes it, not even key by key. Only the web service URL, the
address of the platform, may be left to the national value. The selector flags an incomplete contract, with what it
lacks. A shop with no sale unit works as before. Passwords and keys are never shown back: an empty field keeps the stored
value, the "Remove this value" box drops the value of the sale unit.

The payment, the notification, the refund, the update and the history of an order use the contract of the sale unit it
was placed on. The notification is authenticated in two steps: the order reference it names only finds the order, hence
its contract, then the signature is checked with the REST password of that contract and no other. A notification signed
with the key of another contract is refused.

On a Thelia that does not know sale units, the module hides this section and keeps its single configuration.

## Installation

You can install this module with Composer:

`` `
composer require thelia / payzen-embedded-module: ~ 1.0
`` `

If you can't use Composer, there is a stand-alone version of the module that embeds the necessary dependencies.
Choose the "standalone" branch to download this version and install it on your Thelia from the back office,
or by FTP.

## Use

To use the PayZen module, you must first configure it. To do this, go to your back office,
Modules tab, and activate the PayZen module. Then click on "Configure" on the line of the module, and fill in the
Required information, which you will find in your PayZen Cash Management Tool - &gt; Settings - &gt; Shops
-&gt; *your shop*

During the module test phase, you can define the IP addresses that will be allowed to use the module in the front office,
so as not to let your customers pay for their orders with PayZen during the test phase. Once the module is in production,
you can also restrict the IPs allowed to pay with the module with the "Restricted Production" mode.

## Return URL

For your orders to automatically go to paid status when your customers have paid their orders, you must
Enter a **Return URL** in your PayZen back-office.

This address is formed as follows: `https://www.yoursite.com/payzen-embedded/ipn-callback`
For example, for the `thelia.net` site, the address in test mode and in production mode would be:` https://www.thelia.net/payzen-embedded/ipn-callback`.

You will find the exact address to use in your Thelia back-office, on the PayZen module configuration page.

To set up this return URL go to your PayZen Cash Management Tool -&gt; Settings -&gt;
Shops -&gt; *your shop*, and copy / paste your return URL into the fields "*Shop return URL in test mode*"
and "*Return URL of the store in production mode*".

## Front Office Integration

Most of the integration is done via hooks. The module defines a specific payment page, which allows
Embedded form display: `PayZenEmbedded/templates/frontOffice/default/payzen-embedded/embedded-payment-page.html`

You can style this page to match your specific template.
