{**
 * plugins/generic/integraciones/templates/orcidResult.tpl
 *
 * Copyright (c) 2026 VLIM
 * Author: David Prudencio
 * Distributed under the GNU GPL v3. See <https://www.gnu.org/licenses/>.
 *
 * Result of the ORCID authorization, shown to the author.
 *}
{include file="frontend/components/header.tpl" pageTitle="plugins.generic.integraciones.orcid.page.title"}

<div class="page page_integraciones_orcid">
	<h1>{translate key="plugins.generic.integraciones.orcid.page.title"}</h1>

	{if $orcidStatus == 'aceptado'}
		<p>{translate key="plugins.generic.integraciones.orcid.page.accepted"}</p>
		<p>
			<a href="{$orcidUrl|escape}" target="_blank" rel="noopener">
				<img src="https://orcid.org/assets/vectors/orcid.logo.icon.svg" alt="ORCID" width="16" height="16"> {$orcidUrl|escape}
			</a>
		</p>
	{elseif $orcidStatus == 'rechazado'}
		<p>{translate key="plugins.generic.integraciones.orcid.page.rejected"}</p>
	{else}
		<p>{translate key="plugins.generic.integraciones.orcid.page.error"}</p>
	{/if}
</div>

{include file="frontend/components/footer.tpl"}
