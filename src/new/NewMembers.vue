<template>
	<section class="pc-view iz-app" :aria-label="t('Project members')">
		<header class="pc-view__head">
			<div class="pc-view__heading">
				<h2 class="pc-view__title">
					{{ t('Members') }}
				</h2>
				<p class="pc-view__lede">
					{{ t('Who works on this project, their DRASCIVS responsibilities and their project role.') }}
				</p>
			</div>
			<div v-if="groupChatUrl || showManageActions" class="pc-view__head-actions">
				<a v-if="groupChatUrl"
					class="iz-btn"
					:href="groupChatUrl"
					:title="t('Open the project\'s group chat in Talk')">
					<ChatOutline :size="16" />
					{{ t('Group chat') }}
				</a>
				<template v-if="showManageActions">
					<button type="button"
						class="iz-btn"
						:title="t('Hand the project to the people who carry it out')"
						@click="handingOver = true">
						<HandshakeOutline :size="16" />
						{{ t('Hand over…') }}
					</button>
					<button type="button"
						class="iz-btn"
						@click="openInvite">
						<EmailPlusOutline :size="16" />
						{{ t('Invite external') }}
					</button>
					<button type="button"
						class="iz-btn iz-btn--primary"
						@click="openAdd">
						<Plus :size="16" />
						{{ t('Add member') }}
					</button>
				</template>
			</div>
		</header>

		<p v-if="notice" class="pc-view__notice pc-view__notice--ok" role="status">
			<CheckCircle :size="16" />
			{{ notice }}
		</p>
		<div v-if="inviteLink" class="pc-view__notice pc-invite-link" role="alert">
			<span>{{ t('The email could not be sent. Send this link to {name} yourself; it works for 7 days.', { name: inviteLink.name }) }}</span>
			<input class="iz-input pc-invite-link__url"
				type="text"
				readonly
				:value="inviteLink.url"
				:aria-label="t('Invitation link')"
				@focus="$event.target.select()">
			<button type="button" class="iz-btn iz-btn--sm" @click="copyInviteLink">
				{{ inviteLinkCopied ? t('Copied') : t('Copy link') }}
			</button>
			<button type="button"
				class="iz-btn iz-btn--ghost pc-icon-btn"
				:aria-label="t('Dismiss')"
				@click="inviteLink = null">
				<Close :size="14" />
			</button>
		</div>

		<section v-if="inviting" class="iz-panel pc-member-add" aria-labelledby="pc-invite-title">
			<div class="pc-member-add__head">
				<h3 id="pc-invite-title" class="pc-member-add__title">
					{{ t('Invite an external collaborator') }}
				</h3>
				<button type="button"
					class="iz-btn iz-btn--ghost pc-icon-btn"
					:aria-label="t('Close')"
					@click="closeInvite">
					<Close :size="16" />
				</button>
			</div>

			<div class="pc-member-add__grid">
				<div class="pc-member-add__person">
					<label for="pc-invite-email" class="iz-label pc-member-add__label">{{ t('Email') }}</label>
					<input id="pc-invite-email"
						v-model="inviteDraft.email"
						class="iz-input"
						type="email"
						autocomplete="off"
						:placeholder="t('name@company.com')">
					<label for="pc-invite-name" class="iz-label pc-member-add__label">{{ t('Name') }}</label>
					<input id="pc-invite-name"
						v-model="inviteDraft.name"
						class="iz-input"
						type="text"
						autocomplete="off">
					<label for="pc-invite-company" class="iz-label pc-member-add__label">{{ t('Company') }} <span class="pc-optional">{{ t('(optional)') }}</span></label>
					<input id="pc-invite-company"
						v-model="inviteDraft.company"
						class="iz-input"
						type="text"
						autocomplete="off">
					<label for="pc-invite-end" class="iz-label pc-member-add__label">{{ t('Access ends') }} <span class="pc-optional">{{ t('(optional)') }}</span></label>
					<input id="pc-invite-end"
						v-model="inviteDraft.expiresAt"
						class="iz-input"
						type="date"
						:min="tomorrow">
					<p class="pc-member-hint">
						{{ t('Without a date, access ends at the planned end of work on site, or after 90 days. An external takes one member seat of the organisation and sees only this project.') }}
					</p>
				</div>
				<div class="pc-member-add__roles">
					<RoleChips :label="t('DRASCIVS')"
						label-id="pc-invite-drascivs"
						:options="drascivsOptions"
						:selected="inviteDraft.drascivs"
						:disabled="inviteSaving"
						@toggle="inviteDraft.drascivs = toggled(inviteDraft.drascivs, $event)" />
					<RoleChips :label="t('Project role (optional)')"
						label-id="pc-invite-functional"
						:options="roleOptions"
						:selected="inviteDraft.functional"
						:disabled="inviteSaving"
						@toggle="inviteDraft.functional = toggled(inviteDraft.functional, $event)" />
				</div>
			</div>

			<div class="pc-member-add__foot">
				<span v-if="inviteError" class="pc-member-problem pc-member-problem--error" role="alert">{{ inviteError }}</span>
				<span v-else-if="inviteProblem" class="pc-member-problem">
					<InformationOutline :size="15" />
					{{ inviteProblem }}
				</span>
				<button type="button"
					class="iz-btn iz-btn--ghost"
					:disabled="inviteSaving"
					@click="closeInvite">
					{{ t('Cancel') }}
				</button>
				<button type="button"
					class="iz-btn iz-btn--primary"
					:disabled="!!inviteProblem || inviteSaving"
					@click="invite">
					{{ inviteSaving ? t('Sending…') : t('Send invitation') }}
				</button>
			</div>
		</section>

		<section v-if="adding" class="iz-panel pc-member-add" aria-labelledby="pc-member-add-title">
			<div class="pc-member-add__head">
				<h3 id="pc-member-add-title" class="pc-member-add__title">
					{{ t('Add a member') }}
				</h3>
				<button type="button"
					class="iz-btn iz-btn--ghost pc-icon-btn"
					:aria-label="t('Close')"
					@click="closeAdd">
					<Close :size="16" />
				</button>
			</div>

			<div class="pc-member-add__grid">
				<div class="pc-member-add__person">
					<label for="pc-member-search" class="iz-label pc-member-add__label">{{ t('Person') }}</label>
					<div v-if="candidate" class="pc-member-picked">
						<NcAvatar :user="candidate.id"
							:display-name="candidate.label"
							:size="28"
							:show-user-status="false" />
						<div class="pc-member-picked__text">
							<strong>{{ candidate.label }}</strong>
							<span>{{ candidate.subname }}</span>
						</div>
						<button type="button"
							class="iz-btn iz-btn--ghost pc-icon-btn"
							:aria-label="t('Choose someone other than {name}', { name: candidate.label })"
							@click="clearCandidate">
							<Close :size="14" />
						</button>
					</div>
					<template v-else>
						<input id="pc-member-search"
							v-model="query"
							class="iz-input"
							type="search"
							autocomplete="off"
							:placeholder="t('Search organisation members')"
							@input="search">
						<ul v-if="results.length" class="pc-member-results" :aria-label="t('Search results')">
							<li v-for="user in results" :key="user.id">
								<button type="button" class="pc-member-result" @click="pick(user)">
									<NcAvatar :user="user.id"
										:display-name="user.label"
										:size="28"
										:show-user-status="false" />
									<span class="pc-member-result__text">
										<strong>{{ user.label }}</strong>
										<span>{{ user.subname }}</span>
									</span>
								</button>
							</li>
						</ul>
						<p v-else-if="searching" class="pc-member-hint" role="status">
							{{ t('Searching…') }}
						</p>
						<p v-else-if="searchError" class="pc-member-hint pc-member-hint--error" role="alert">
							{{ searchError }}
						</p>
						<p v-else-if="searchedFor && searchedFor === query.trim()" class="pc-member-hint">
							{{ t('No one found who is not already on the project.') }}
						</p>
					</template>
					<p class="pc-member-hint">
						{{ t('Only people in this organisation who are not on the project yet.') }}
					</p>
				</div>
				<div class="pc-member-add__roles">
					<RoleChips :label="t('DRASCIVS')"
						label-id="pc-add-drascivs"
						:options="drascivsOptions"
						:selected="addDraft.drascivs"
						:disabled="addSaving"
						@toggle="addDraft.drascivs = toggled(addDraft.drascivs, $event)" />
					<RoleChips :label="t('Project role')"
						label-id="pc-add-functional"
						:options="roleOptions"
						:selected="addDraft.functional"
						:disabled="addSaving"
						@toggle="addDraft.functional = toggled(addDraft.functional, $event)" />
				</div>
			</div>

			<div class="pc-member-add__foot">
				<span v-if="addError" class="pc-member-problem pc-member-problem--error" role="alert">{{ addError }}</span>
				<span v-else-if="addProblem" class="pc-member-problem">
					<InformationOutline :size="15" />
					{{ addProblem }}
				</span>
				<button type="button"
					class="iz-btn iz-btn--ghost"
					:disabled="addSaving"
					@click="closeAdd">
					{{ t('Cancel') }}
				</button>
				<button type="button"
					class="iz-btn iz-btn--primary"
					:disabled="!!addProblem || addSaving"
					@click="add">
					{{ addSaving ? t('Adding…') : t('Add to project') }}
				</button>
			</div>
		</section>

		<div v-if="loading" class="iz-empty" role="status">
			{{ t('Loading members…') }}
		</div>
		<div v-else-if="error" class="iz-empty pc-view__failure" role="alert">
			<span>{{ error }}</span>
			<button type="button" class="iz-btn" @click="load">
				{{ t('Try again') }}
			</button>
		</div>
		<section v-else class="iz-panel iz-panel--list pc-members" :aria-label="t('Project members')">
			<div v-if="!members.length" class="pc-members__empty">
				{{ t('No members yet.') }}
			</div>
			<template v-else>
				<div class="pc-members__head pc-members__grid" aria-hidden="true">
					<span>{{ t('Member') }}</span>
					<span v-for="column in columns"
						:key="column.value"
						class="pc-members__role-head"
						:class="{ 'pc-members__role-head--empty': !column.count }">
						<span class="pc-members__letter">{{ column.letter }}</span>
						<span class="pc-members__role-name">{{ column.label }}</span>
					</span>
					<span>{{ t('Project role') }}</span>
					<span class="pc-members__actions-head">{{ t('Actions') }}</span>
				</div>
				<ul class="pc-members__list">
					<li v-for="member in members"
						:key="member.id"
						class="pc-member"
						:class="{ 'pc-member--editing': editingId === member.id }">
						<div class="pc-member__row pc-members__grid">
							<div class="pc-member__who">
								<NcAvatar :user="member.id"
									:display-name="member.displayName || member.id"
									:size="32"
									:show-user-status="false" />
								<div class="pc-member__identity">
									<div class="pc-member__name-line">
										<span class="pc-member__name">{{ member.displayName || member.id }}</span>
										<span v-if="member.isOwner" class="iz-pill iz-pill--accent pc-member__owner">{{ t('Owner') }}</span>
										<span v-if="member.external" class="iz-pill pc-pill pc-member__external">{{ externalLabel(member.external) }}</span>
										<span v-if="member.external && member.external.expiresAt"
											class="iz-pill pc-pill"
											:class="{ 'iz-pill--warning': endsSoon(member.external) }">{{ t('Ends {date}', { date: shortDate(member.external.expiresAt) }) }}</span>
									</div>
									<span class="pc-member__meta">{{ memberMeta(member) }}</span>
								</div>
							</div>
							<template v-for="role in drascivsOptions">
								<button v-if="editingId === member.id"
									:key="'toggle-' + role.value"
									type="button"
									class="pc-cell pc-cell--toggle"
									:aria-pressed="String(editDraft.drascivs.includes(role.value))"
									:aria-label="t('{role} — {name}', { role: role.label, name: member.displayName || member.id })"
									:title="role.label"
									:disabled="editSaving"
									@click="editDraft.drascivs = toggled(editDraft.drascivs, role.value)">
									<span v-if="editDraft.drascivs.includes(role.value)" class="pc-tick"><Check :size="14" /></span>
									<span v-else class="pc-tick pc-tick--off" />
								</button>
								<span v-else
									:key="'cell-' + role.value"
									class="pc-cell"
									:title="holds(member, role.value) ? t('{name} is {role}', { name: member.displayName || member.id, role: role.label }) : t('{name} is not {role}', { name: member.displayName || member.id, role: role.label })">
									<span v-if="holds(member, role.value)" class="pc-tick"><Check :size="14" /><span class="pc-sr-only">{{ role.label }}</span></span>
									<span v-else class="pc-dot-off" aria-hidden="true" />
								</span>
							</template>
							<div class="pc-member__pills pc-member__pills--drascivs" :aria-label="t('DRASCIVS roles of {name}', { name: member.displayName || member.id })">
								<span v-for="role in rolesOf(editingId === member.id ? { drascivsRoles: editDraft.drascivs } : member)" :key="role" class="iz-pill pc-pill">{{ drascivsLabel(role) }}</span>
								<span v-if="editingId !== member.id && !rolesOf(member).length" class="pc-member__none">{{ t('No DRASCIVS role') }}</span>
							</div>
							<div class="pc-member__pills" :aria-label="t('Project roles of {name}', { name: member.displayName || member.id })">
								<span v-for="role in projectRolesOf(editingId === member.id ? { functionalRoleKeys: editDraft.functional } : member)"
									:key="role.value"
									class="iz-pill pc-pill"
									:class="'pc-tone--' + role.tone">{{ role.label }}</span>
								<span v-if="editingId !== member.id && !projectRolesOf(member).length" class="pc-member__none">{{ t('None') }}</span>
							</div>
							<div class="pc-member__actions">
								<template v-if="editingId === member.id">
									<button type="button"
										class="iz-btn iz-btn--ghost iz-btn--sm"
										:disabled="editSaving"
										@click="cancelEdit">
										{{ t('Cancel') }}
									</button>
									<button type="button"
										class="iz-btn iz-btn--primary iz-btn--sm"
										:disabled="!!editProblem || editSaving"
										@click="saveEdit(member)">
										{{ editSaving ? t('Saving…') : t('Save') }}
									</button>
								</template>
								<template v-else-if="removingId === member.id">
									<button type="button"
										class="iz-btn iz-btn--ghost iz-btn--sm"
										:disabled="removeSaving"
										@click="cancelRemove">
										{{ t('Cancel') }}
									</button>
									<button type="button"
										class="iz-btn iz-btn--danger iz-btn--sm"
										:disabled="removeSaving"
										@click="remove(member)">
										{{ removeSaving ? t('Removing…') : (member.external ? t('Revoke') : t('Remove')) }}
									</button>
								</template>
								<template v-else-if="endDateId === member.id">
									<button type="button"
										class="iz-btn iz-btn--ghost iz-btn--sm"
										:disabled="endDateSaving"
										@click="cancelEndDate">
										{{ t('Cancel') }}
									</button>
									<button type="button"
										class="iz-btn iz-btn--primary iz-btn--sm"
										:disabled="!endDateDraft || endDateSaving"
										@click="saveEndDate(member.external, member.displayName || member.id)">
										{{ endDateSaving ? t('Saving…') : t('Save') }}
									</button>
								</template>
								<template v-else>
									<button v-if="talkEnabled && !isSelf(member)"
										type="button"
										class="iz-btn iz-btn--ghost iz-btn--sm"
										:disabled="chatOpeningId !== null"
										:aria-label="t('Chat with {name}', { name: member.displayName || member.id })"
										@click="openChat(member)">
										<ChatOutline :size="14" />
										{{ chatOpeningId === String(member.id) ? t('Opening…') : t('Chat') }}
									</button>
									<button v-if="canManage"
										type="button"
										class="iz-btn iz-btn--sm"
										:disabled="editingId !== null"
										:aria-label="t('Edit roles of {name}', { name: member.displayName || member.id })"
										@click="startEdit(member)">
										{{ t('Edit') }}
									</button>
									<button v-if="canManage && member.external"
										type="button"
										class="iz-btn iz-btn--sm"
										:disabled="editingId !== null"
										:aria-label="t('Change when access ends for {name}', { name: member.displayName || member.id })"
										@click="startEndDate(member.external)">
										{{ t('End date') }}
									</button>
									<button v-if="canManage && !member.isOwner"
										type="button"
										class="iz-btn iz-btn--ghost iz-btn--sm pc-icon-btn"
										:disabled="editingId !== null"
										:title="removeLabel(member)"
										:aria-label="removeLabel(member)"
										@click="startRemove(member)">
										<AccountRemoveOutline :size="16" />
									</button>
								</template>
							</div>
						</div>
						<p v-if="chatError && chatError.id === String(member.id)" class="pc-member-problem pc-member-problem--error pc-member__chat-error" role="alert">
							{{ chatError.message }}
						</p>
						<div v-if="removingId === member.id" class="pc-member__editor" role="alert">
							<p class="pc-member-problem">
								<InformationOutline :size="15" />
								{{ t('{name} loses access to the board, files and chat of this project. Their private project files move to the project owner.', { name: member.displayName || member.id }) }}
							</p>
							<p v-if="removeError" class="pc-member-problem pc-member-problem--error">
								{{ removeError }}
							</p>
						</div>
						<div v-if="endDateId === member.id" class="pc-member__editor">
							<label :for="'pc-end-' + member.id" class="iz-label">{{ t('Access ends') }}</label>
							<input :id="'pc-end-' + member.id"
								v-model="endDateDraft"
								class="iz-input pc-end-date"
								type="date"
								:min="tomorrow"
								:disabled="endDateSaving">
							<p v-if="endDateError" class="pc-member-problem pc-member-problem--error" role="alert">
								{{ endDateError }}
							</p>
						</div>
						<div v-if="editingId === member.id" class="pc-member__editor">
							<p class="pc-member__editor-hint">
								{{ t('Tick the responsibilities in the row above.') }}
							</p>
							<RoleChips class="pc-member__editor-drascivs"
								:label="t('DRASCIVS')"
								:label-id="'pc-edit-drascivs-' + member.id"
								:options="drascivsOptions"
								:selected="editDraft.drascivs"
								:disabled="editSaving"
								@toggle="editDraft.drascivs = toggled(editDraft.drascivs, $event)" />
							<RoleChips :label="t('Project role')"
								:label-id="'pc-edit-functional-' + member.id"
								:options="roleOptions"
								:selected="editDraft.functional"
								:disabled="editSaving"
								@toggle="editDraft.functional = toggled(editDraft.functional, $event)" />
							<p v-if="editError" class="pc-member-problem pc-member-problem--error" role="alert">
								{{ editError }}
							</p>
							<p v-else-if="editProblem" class="pc-member-problem">
								<InformationOutline :size="15" />
								{{ editProblem }}
							</p>
						</div>
					</li>
				</ul>
				<div class="pc-members__foot pc-members__grid">
					<span class="pc-members__count">{{ members.length === 1 ? t('1 member') : t('{n} members', { n: members.length }) }}<span class="pc-members__count-hint" aria-hidden="true"> {{ t('· holders per responsibility') }}</span></span>
					<span v-for="column in columns"
						:key="column.value"
						class="pc-members__holders"
						aria-hidden="true">
						<span class="iz-pill pc-pill" :class="{ 'iz-pill--warning': !column.count }">{{ column.count }}</span>
					</span>
					<span class="pc-members__unassigned">
						<template v-if="unassigned.length">{{ t('Not assigned: {roles}', { roles: unassigned.join(', ') }) }}</template>
						<template v-else>{{ t('Every responsibility is held') }}</template>
					</span>
				</div>
			</template>
		</section>

		<section v-if="!loading && !error && invited.length" class="iz-panel iz-panel--list pc-invited" aria-labelledby="pc-invited-title">
			<h3 id="pc-invited-title" class="pc-invited__title">
				{{ t('Invited, not accepted yet') }}
			</h3>
			<ul class="pc-members__list">
				<li v-for="person in invited" :key="person.userId" class="pc-member">
					<div class="pc-invited__row">
						<div class="pc-member__who">
							<NcAvatar :display-name="person.displayName || person.email || person.userId"
								:size="32"
								:disable-menu="true"
								:show-user-status="false" />
							<div class="pc-member__identity">
								<div class="pc-member__name-line">
									<span class="pc-member__name">{{ person.displayName || person.email }}</span>
									<span class="iz-pill pc-pill pc-member__external">{{ externalLabel(person) }}</span>
									<span class="iz-pill pc-pill iz-pill--warning">{{ t('Invitation pending') }}</span>
								</div>
								<span class="pc-member__meta">{{ invitedMeta(person) }}</span>
							</div>
						</div>
						<div v-if="canManage" class="pc-member__actions">
							<template v-if="cancellingId === person.userId">
								<button type="button"
									class="iz-btn iz-btn--ghost iz-btn--sm"
									:disabled="invitedBusy"
									@click="cancellingId = null">
									{{ t('Keep') }}
								</button>
								<button type="button"
									class="iz-btn iz-btn--danger iz-btn--sm"
									:disabled="invitedBusy"
									@click="cancelInvitation(person)">
									{{ invitedBusy ? t('Cancelling…') : t('Cancel invitation') }}
								</button>
							</template>
							<template v-else-if="endDateId === person.userId">
								<button type="button"
									class="iz-btn iz-btn--ghost iz-btn--sm"
									:disabled="endDateSaving"
									@click="cancelEndDate">
									{{ t('Cancel') }}
								</button>
								<button type="button"
									class="iz-btn iz-btn--primary iz-btn--sm"
									:disabled="!endDateDraft || endDateSaving"
									@click="saveEndDate(person, person.displayName || person.email)">
									{{ endDateSaving ? t('Saving…') : t('Save') }}
								</button>
							</template>
							<template v-else>
								<button type="button"
									class="iz-btn iz-btn--sm"
									:disabled="invitedBusy"
									@click="resend(person)">
									{{ resendingId === person.userId ? t('Sending…') : t('Resend') }}
								</button>
								<button type="button"
									class="iz-btn iz-btn--sm"
									:disabled="invitedBusy"
									@click="startEndDate(person)">
									{{ t('End date') }}
								</button>
								<button type="button"
									class="iz-btn iz-btn--ghost iz-btn--sm pc-icon-btn"
									:disabled="invitedBusy"
									:title="t('Cancel the invitation of {name}', { name: person.displayName || person.email })"
									:aria-label="t('Cancel the invitation of {name}', { name: person.displayName || person.email })"
									@click="startCancel(person)">
									<AccountRemoveOutline :size="16" />
								</button>
							</template>
						</div>
					</div>
					<div v-if="endDateId === person.userId" class="pc-member__editor">
						<label :for="'pc-end-' + person.userId" class="iz-label">{{ t('Access ends') }}</label>
						<input :id="'pc-end-' + person.userId"
							v-model="endDateDraft"
							class="iz-input pc-end-date"
							type="date"
							:min="tomorrow"
							:disabled="endDateSaving">
						<p v-if="endDateError" class="pc-member-problem pc-member-problem--error" role="alert">
							{{ endDateError }}
						</p>
					</div>
					<p v-if="invitedError && invitedErrorFor === person.userId" class="pc-member-problem pc-member-problem--error pc-invited__error" role="alert">
						{{ invitedError }}
					</p>
				</li>
			</ul>
		</section>

		<HandoverDialog v-if="handingOver"
			:project-id="Number(projectId)"
			:organization-id="Number(organizationId) > 0 ? Number(organizationId) : null"
			@close="handingOver = false"
			@done="load()" />
	</section>
</template>

<script>
import NcAvatar from '@nextcloud/vue/components/NcAvatar'
import Plus from 'vue-material-design-icons/Plus.vue'
import Close from 'vue-material-design-icons/Close.vue'
import CheckCircle from 'vue-material-design-icons/CheckCircle.vue'
import ChatOutline from 'vue-material-design-icons/ChatOutline.vue'
import InformationOutline from 'vue-material-design-icons/InformationOutline.vue'
import Check from 'vue-material-design-icons/Check.vue'
import AccountRemoveOutline from 'vue-material-design-icons/AccountRemoveOutline.vue'
import EmailPlusOutline from 'vue-material-design-icons/EmailPlusOutline.vue'
import HandshakeOutline from 'vue-material-design-icons/HandshakeOutline.vue'
import HandoverDialog from './HandoverDialog.vue'
import RoleChips from './RoleChips.vue'
import { generateUrl } from '@nextcloud/router'
import { api, errorMessage, actionMessage } from './api.js'
import { t } from './l10n.mjs'
import { DRASCIVS, rolesOf, drascivsLabel, projectRoleOptions, coverage, draftProblem, toggled, inviteProblem, externalLabel, shortDate, endsSoon, isoDay } from './members.js'

function emptyInvite() {
	return { email: '', name: '', company: '', expiresAt: '', drascivs: [], functional: [] }
}

// Members for the modern interface. It uses the endpoints the current
// interface calls — list, add, update roles, organisation search — through
// strict reads, so a failure is shown instead of an empty team.
export default {
	name: 'NewMembers',
	components: { NcAvatar, Plus, Close, CheckCircle, ChatOutline, InformationOutline, Check, AccountRemoveOutline, EmailPlusOutline, HandshakeOutline, HandoverDialog, RoleChips },
	props: {
		projectId: { type: [String, Number], required: true },
		currentUserId: { type: String, default: '' },
		organizationId: { type: [String, Number], default: null },
		canManage: { type: Boolean, default: false },
		// The project's group chat in Talk, and whether Talk is on at all.
		groupChatUrl: { type: String, default: '' },
		talkEnabled: { type: Boolean, default: true },
	},
	data() {
		return {
			members: [],
			functionalRoles: [],
			handingOver: false,
			loading: false,
			error: '',
			request: 0,
			notice: '',
			adding: false,
			query: '',
			searchedFor: '',
			results: [],
			searching: false,
			searchError: '',
			searchRequest: 0,
			searchTimer: null,
			candidate: null,
			addDraft: { drascivs: [], functional: [] },
			addSaving: false,
			addError: '',
			editingId: null,
			editDraft: { drascivs: [], functional: [] },
			editSaving: false,
			editError: '',
			removingId: null,
			removeSaving: false,
			removeError: '',
			// Chat on a member opens this project's private chat with them in Talk.
			chatOpeningId: null,
			chatError: null,
			// External collaborators: the invite form, those who have not
			// accepted yet, and the end date being changed.
			invited: [],
			inviting: false,
			inviteDraft: emptyInvite(),
			inviteSaving: false,
			inviteError: '',
			inviteLink: null,
			inviteLinkCopied: false,
			endDateId: null,
			endDateDraft: '',
			endDateSaving: false,
			endDateError: '',
			resendingId: null,
			cancellingId: null,
			invitedBusy: false,
			invitedError: '',
			invitedErrorFor: null,
		}
	},
	computed: {
		// Hand over, invite and add are for people who manage the project, and
		// step aside while one of their forms is open.
		showManageActions() { return this.canManage && !this.adding && !this.inviting && !this.loading && !this.error },
		drascivsOptions() { return DRASCIVS },
		roleOptions() { return projectRoleOptions(this.functionalRoles) },
		// One matrix column per responsibility, with how many members hold it.
		columns() { return coverage(this.members).map(row => ({ ...row, count: row.holders.length })) },
		unassigned() { return this.columns.filter(column => !column.count).map(column => column.label) },
		addProblem() { return draftProblem({ needsPerson: true, person: this.candidate, ...this.addDraft }) },
		editProblem() { return draftProblem(this.editDraft) },
		inviteProblem() { return inviteProblem(this.inviteDraft) },
		tomorrow() { return isoDay(new Date(Date.now() + 86400000)) },
	},
	watch: {
		projectId: { immediate: true, handler() { this.load() } },
	},
	mounted() {
		window.addEventListener('pageshow', this.onPageShow)
	},
	beforeDestroy() {
		window.removeEventListener('pageshow', this.onPageShow)
		this.request++
		this.searchRequest++
		clearTimeout(this.searchTimer)
	},
	methods: {
		// The private chat for this project with one member: the same Talk
		// conversation Communicatie's direct chats use, made on first use.
		async openChat(member) {
			if (this.chatOpeningId !== null || !member?.id) return
			const id = String(member.id)
			this.chatOpeningId = id
			this.chatError = null
			try {
				const token = String((await api.directChat(this.projectId, id))?.talkConversationToken || '').trim()
				if (!token) throw new Error('No conversation')
				window.location.assign(generateUrl('/call/' + encodeURIComponent(token)))
			} catch (error) {
				this.chatError = { id, message: actionMessage(error, t('The chat could not be opened.')) }
				this.chatOpeningId = null
			}
		},
		// Coming back from Talk with the browser's Back button shows this page
		// from memory; the button should not still say it is opening.
		onPageShow(event) {
			if (event?.persisted) this.chatOpeningId = null
		},
		rolesOf,
		drascivsLabel,
		toggled,
		externalLabel,
		shortDate,
		endsSoon,
		holds(member, role) { return rolesOf(member).includes(role) },
		isSelf(member) { return !!this.currentUserId && String(member.id) === this.currentUserId },
		memberMeta(member) {
			if (this.editingId === member.id) return t('{id} · editing', { id: member.id })
			if (member.external) return member.external.email || t('External collaborator')
			return this.isSelf(member) ? t('{id} · you', { id: member.id }) : member.id
		},
		projectRolesOf(member) {
			const keys = member.functionalRoleKeys || []
			return keys.map(key => this.roleOptions.find(option => option.value === key) || { value: key, label: key, tone: 2 })
		},
		async load() {
			const request = ++this.request
			this.loading = true
			this.error = ''
			try {
				const data = await api.members(this.projectId)
				if (request !== this.request) return
				if (!Array.isArray(data?.members)) throw new Error('Invalid members response')
				this.members = data.members
				this.invited = Array.isArray(data.invitedExternals) ? data.invitedExternals : []
				this.functionalRoles = Array.isArray(data.functionalRoles) ? data.functionalRoles : []
			} catch (e) {
				if (request !== this.request) return
				this.members = []
				this.error = errorMessage(e)
			} finally {
				if (request === this.request) this.loading = false
			}
		},
		removeLabel(member) {
			const name = member.displayName || member.id
			return member.external ? t('Revoke the access of {name}', { name }) : t('Remove {name} from the project', { name })
		},
		openAdd() {
			this.notice = ''
			this.adding = true
			this.closeInvite()
			this.cancelEdit()
		},
		openInvite() {
			this.notice = ''
			this.inviteLink = null
			this.inviting = true
			this.closeAdd()
			this.cancelEdit()
			this.cancelEndDate()
			this.$nextTick(() => this.$el.querySelector('#pc-invite-email')?.focus())
		},
		closeInvite() {
			this.inviting = false
			this.inviteDraft = emptyInvite()
			this.inviteError = ''
		},
		async invite() {
			if (this.inviteProblem || this.inviteSaving) return
			const draft = this.inviteDraft
			const name = draft.name.trim()
			this.inviteSaving = true
			this.inviteError = ''
			try {
				const result = await api.inviteExternal(this.projectId, {
					email: draft.email.trim(),
					displayName: name,
					company: draft.company.trim() || null,
					expiresAt: draft.expiresAt || null,
					drascivsRoles: draft.drascivs,
					functionalRoleKeys: draft.functional,
				})
				this.closeInvite()
				this.showSent(name, result, result?.activated
					? t('{name} already has a guest account and was added to the project.', { name })
					: t('An invitation was sent to {name}.', { name }))
				await this.load()
			} catch (e) {
				this.inviteError = actionMessage(e, t('The invitation could not be sent.'))
			} finally {
				this.inviteSaving = false
			}
		},
		// When the email failed the server returns the link, to pass on by hand.
		showSent(name, result, message) {
			this.inviteLinkCopied = false
			if (result?.inviteUrl) {
				this.notice = ''
				this.inviteLink = { name, url: result.inviteUrl }
			} else {
				this.inviteLink = null
				this.notice = message
			}
		},
		async copyInviteLink() {
			try {
				await navigator.clipboard.writeText(this.inviteLink.url)
				this.inviteLinkCopied = true
			} catch {
				this.$el.querySelector('.pc-invite-link__url')?.select()
			}
		},
		invitedMeta(person) {
			return [
				person.email,
				person.invitedAt && t('invited {date}', { date: shortDate(person.invitedAt) }),
				person.expiresAt && t('access until {date}', { date: shortDate(person.expiresAt) }),
			].filter(Boolean).join(' · ')
		},
		failInvited(person, e, fallback) {
			this.invitedError = actionMessage(e, fallback)
			this.invitedErrorFor = person.userId
		},
		async resend(person) {
			if (this.invitedBusy) return
			const name = person.displayName || person.email
			this.invitedBusy = true
			this.resendingId = person.userId
			this.invitedError = ''
			try {
				const result = await api.resendExternal(this.projectId, person.userId)
				this.showSent(name, result, t('A new invitation was sent to {name}. The previous link no longer works.', { name }))
			} catch (e) {
				this.failInvited(person, e, t('The invitation could not be sent again.'))
			} finally {
				this.invitedBusy = false
				this.resendingId = null
			}
		},
		startCancel(person) {
			this.cancelEndDate()
			this.cancellingId = person.userId
			this.invitedError = ''
		},
		async cancelInvitation(person) {
			if (this.invitedBusy) return
			this.invitedBusy = true
			this.invitedError = ''
			try {
				await api.revokeExternal(this.projectId, person.userId)
				this.invited = this.invited.filter(existing => existing.userId !== person.userId)
				this.notice = t('The invitation of {name} was cancelled.', { name: person.displayName || person.email })
				this.cancellingId = null
			} catch (e) {
				this.failInvited(person, e, t('The invitation could not be cancelled.'))
			} finally {
				this.invitedBusy = false
			}
		},
		startEndDate(external) {
			this.cancelEdit()
			this.cancelRemove()
			this.cancellingId = null
			this.notice = ''
			this.endDateId = external.userId
			this.endDateDraft = external.expiresAt ? String(external.expiresAt).slice(0, 10) : ''
			this.endDateError = ''
		},
		cancelEndDate() {
			this.endDateId = null
			this.endDateDraft = ''
			this.endDateError = ''
		},
		async saveEndDate(external, name) {
			if (!this.endDateDraft || this.endDateSaving) return
			this.endDateSaving = true
			this.endDateError = ''
			try {
				const result = await api.changeExternalEndDate(this.projectId, external.userId, this.endDateDraft)
				const expiresAt = result?.grant?.expiresAt || this.endDateDraft
				this.members = this.members.map(member => member.external && member.external.userId === external.userId
					? { ...member, external: { ...member.external, expiresAt } }
					: member)
				this.invited = this.invited.map(person => person.userId === external.userId ? { ...person, expiresAt } : person)
				this.notice = t('The access of {name} now ends on {date}.', { name, date: shortDate(expiresAt) })
				this.cancelEndDate()
			} catch (e) {
				this.endDateError = actionMessage(e, t('The end date could not be changed.'))
			} finally {
				this.endDateSaving = false
			}
		},
		closeAdd() {
			this.adding = false
			this.query = ''
			this.searchedFor = ''
			this.results = []
			this.searchError = ''
			this.searchRequest++
			clearTimeout(this.searchTimer)
			this.candidate = null
			this.addDraft = { drascivs: [], functional: [] }
			this.addError = ''
		},
		search() {
			clearTimeout(this.searchTimer)
			const query = this.query.trim()
			const request = ++this.searchRequest
			this.searchError = ''
			if (!query) {
				this.results = []
				this.searching = false
				this.searchedFor = ''
				return
			}
			this.searching = true
			this.searchTimer = setTimeout(async () => {
				try {
					const data = await api.searchUsers(query, Number(this.organizationId) > 0 ? Number(this.organizationId) : null)
					if (request !== this.searchRequest) return
					if (!Array.isArray(data?.users)) throw new Error('Invalid search response')
					const existing = new Set(this.members.map(member => String(member.id)))
					this.results = data.users
						.filter(user => !existing.has(String(user.id)))
						.map(user => ({ id: String(user.id), label: user.displayName || user.label || String(user.id), subname: user.subname || String(user.id) }))
					this.searchedFor = query
				} catch (e) {
					if (request !== this.searchRequest) return
					this.results = []
					this.searchError = actionMessage(e, t('Organisation members could not be searched.'))
				} finally {
					if (request === this.searchRequest) this.searching = false
				}
			}, 250)
		},
		pick(user) {
			this.candidate = user
			this.results = []
			this.addError = ''
		},
		clearCandidate() {
			this.candidate = null
			this.query = ''
			this.searchedFor = ''
			this.$nextTick(() => this.$el.querySelector('#pc-member-search')?.focus())
		},
		async add() {
			if (this.addProblem || this.addSaving) return
			const candidate = this.candidate
			this.addSaving = true
			this.addError = ''
			try {
				const result = await api.addMember(this.projectId, candidate.id, this.addDraft.drascivs, this.addDraft.functional)
				this.closeAdd()
				this.notice = result?.alreadyMember ? t('{name} is already on this project.', { name: candidate.label }) : t('{name} was added to the project.', { name: candidate.label })
				await this.load()
			} catch (e) {
				this.addError = actionMessage(e, t('The member could not be added.'))
			} finally {
				this.addSaving = false
			}
		},
		startRemove(member) {
			this.cancelEndDate()
			this.notice = ''
			this.removingId = member.id
			this.removeError = ''
		},
		cancelRemove() {
			this.removingId = null
			this.removeError = ''
		},
		async remove(member) {
			if (this.removeSaving) return
			this.removeSaving = true
			this.removeError = ''
			try {
				// An external leaves when their access is revoked, which also ends the grant.
				if (member.external) {
					await api.revokeExternal(this.projectId, member.id)
				} else {
					await api.removeMember(this.projectId, member.id)
				}
				this.members = this.members.filter(existing => String(existing.id) !== String(member.id))
				this.notice = member.external
					? t('The access of {name} was revoked.', { name: member.displayName || member.id })
					: t('{name} was removed from the project.', { name: member.displayName || member.id })
				this.cancelRemove()
			} catch (e) {
				this.removeError = actionMessage(e, t('The member could not be removed.'))
			} finally {
				this.removeSaving = false
			}
		},
		startEdit(member) {
			this.cancelRemove()
			this.cancelEndDate()
			this.notice = ''
			this.editingId = member.id
			this.editDraft = { drascivs: [...rolesOf(member)], functional: [...(member.functionalRoleKeys || [])] }
			this.editError = ''
		},
		cancelEdit() {
			this.editingId = null
			this.editDraft = { drascivs: [], functional: [] }
			this.editError = ''
		},
		async saveEdit(member) {
			if (this.editProblem || this.editSaving) return
			this.editSaving = true
			this.editError = ''
			try {
				const result = await api.updateMemberRoles(this.projectId, member.id, this.editDraft.drascivs, this.editDraft.functional)
				const updated = result?.member || { drascivsRoles: this.editDraft.drascivs, functionalRoleKeys: this.editDraft.functional }
				this.members = this.members.map(existing => String(existing.id) === String(member.id) ? { ...existing, ...updated } : existing)
				this.notice = t('Roles updated for {name}.', { name: member.displayName || member.id })
				this.cancelEdit()
			} catch (e) {
				this.editError = actionMessage(e, t('The roles could not be saved.'))
			} finally {
				this.editSaving = false
			}
		},
	},
}
</script>

<style scoped>
.pc-icon-btn { width: 32px; height: 32px; padding: 0; }
.pc-view__head-actions { display: flex; gap: var(--iz-gap-tight); flex-wrap: wrap; }
.pc-optional { font-weight: 400; color: var(--iz-text-secondary); }
.pc-end-date { max-width: 200px; }

/* External collaborators */
.pc-invite-link { flex-wrap: wrap; background: var(--iz-warning-bg); color: var(--iz-warning-text); }
.pc-invite-link__url { flex: 1 1 260px; min-width: 0; font-family: monospace; font-size: var(--iz-fs-xs); }
.pc-member__external { background: var(--iz-surface-inset); color: var(--iz-text-secondary); }
.pc-invited__title { margin: 0; padding: var(--iz-pad-row); padding-inline: var(--iz-pad-panel); border-bottom: 1px solid var(--iz-border); font-size: var(--iz-fs-micro); font-weight: 700; color: var(--iz-text-secondary); text-transform: uppercase; letter-spacing: 0.5px; }
.pc-invited__row { display: flex; align-items: center; justify-content: space-between; gap: var(--iz-gap); flex-wrap: wrap; padding: var(--iz-pad-row); padding-inline: var(--iz-pad-panel); }
.pc-invited__error { padding: 0 var(--iz-pad-panel) var(--iz-pad-card) calc(var(--iz-pad-panel) + 44px); }
.iz-btn:disabled { cursor: default; opacity: 0.5; }

/* Add a member */
.pc-member-add { display: flex; flex-direction: column; gap: var(--iz-gap); }
.pc-member-add__head { display: flex; align-items: center; justify-content: space-between; gap: var(--iz-gap-tight); }
.pc-member-add__title { margin: 0; font-family: 'Space Grotesk', system-ui, -apple-system, sans-serif; font-size: var(--iz-fs-lg); font-weight: 600; color: var(--iz-text); }
.pc-member-add__grid { display: grid; grid-template-columns: minmax(240px, 300px) minmax(0, 1fr); gap: calc(var(--iz-gap) * 1.5); align-items: start; }
.pc-member-add__person { display: flex; flex-direction: column; gap: 6px; min-width: 0; }
.pc-member-add__label { margin: 0; }
.pc-member-add__roles { display: flex; flex-direction: column; gap: var(--iz-gap); min-width: 0; }
.pc-member-add__foot { display: flex; align-items: center; justify-content: flex-end; gap: var(--iz-gap-tight); flex-wrap: wrap; padding-top: var(--iz-gap); border-top: 1px solid var(--iz-border); }
.pc-member-add__foot .pc-member-problem { margin-inline-end: auto; }
.pc-member-picked { display: flex; align-items: center; gap: var(--iz-gap-tight); padding: 8px 10px; border: 1px solid var(--iz-accent); border-radius: var(--iz-radius); background: var(--iz-accent-bg); }
.pc-member-picked__text, .pc-member-result__text { display: flex; flex-direction: column; min-width: 0; flex-grow: 1; text-align: start; }
.pc-member-picked__text strong, .pc-member-result__text strong { font-size: var(--iz-fs-md); font-weight: 600; color: var(--iz-text); }
.pc-member-picked__text span, .pc-member-result__text span { font-size: var(--iz-fs-xs); color: var(--iz-text-secondary); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.pc-member-results { margin: 0; padding: 4px; list-style: none; border: 1px solid var(--iz-border-strong); border-radius: var(--iz-radius); background: var(--iz-surface); box-shadow: var(--iz-shadow); max-height: 240px; overflow-y: auto; }
.pc-member-result { display: flex; align-items: center; gap: var(--iz-gap-tight); width: 100%; min-height: 44px; padding: 6px 8px; margin: 0; border: 0; border-radius: var(--iz-radius-sm); background: transparent; cursor: pointer; }
.pc-member-result:hover, .pc-member-result:focus-visible { background: var(--iz-surface-subtle); }
.pc-member-hint { margin: 0; font-size: var(--iz-fs-xs); color: var(--iz-text-secondary); }
.pc-member-hint--error { color: var(--iz-danger-text); }
.pc-member-problem { display: inline-flex; align-items: center; gap: 6px; margin: 0; font-size: var(--iz-fs-sm); color: var(--iz-warning-text); }
.pc-member-problem--error { color: var(--iz-danger-text); }

/* The team: a DRASCIVS matrix, one column per responsibility */
.pc-members { min-width: 0; container: pc-members / inline-size; }
/* Every row is its own grid, so the actions column has one fixed width for all of them: sized
   to each row's own buttons, a row with Chat, Edit and Remove pushed its responsibility columns
   out of line with the header and the owner's row. Chatten, Bewerken and Remove need 209px;
   an external's fourth button (End date) wraps to a second line. The matrix still fits the
   narrowest container that shows it: 180 + 8 × 58 + 130 + 224 + 10 gaps of 6 = 1058px of 1081px.
   The 6px gaps leave the project role column room for a pill such as Aanvrager/ontwikkelaar. */
.pc-members__grid { display: grid; grid-template-columns: minmax(180px, 1.3fr) repeat(8, 58px) minmax(130px, 1fr) 224px; column-gap: 6px; align-items: center; }
.pc-members__head { padding: 8px var(--iz-pad-panel); background: var(--iz-surface-subtle); border-bottom: 1px solid var(--iz-border); font-size: var(--iz-fs-micro); font-weight: 700; color: var(--iz-text-secondary); text-transform: uppercase; letter-spacing: 0.5px; align-items: end; }
.pc-members__role-head { display: flex; flex-direction: column; align-items: center; gap: 1px; padding: 4px 0; border-radius: var(--iz-radius-sm); text-transform: none; letter-spacing: 0; }
.pc-members__letter { font-family: 'Space Grotesk', system-ui, -apple-system, sans-serif; font-size: var(--iz-fs-md); font-weight: 700; color: var(--iz-text); }
.pc-members__role-name { font-size: 9px; font-weight: 600; }
.pc-members__role-head--empty { background: var(--iz-warning-bg); }
.pc-members__role-head--empty .pc-members__letter, .pc-members__role-head--empty .pc-members__role-name { color: var(--iz-warning-text); }
.pc-members__actions-head { text-align: end; }
.pc-members__list { margin: 0; padding: 0; list-style: none; }
.pc-member { border-bottom: 1px solid var(--iz-border); }
.pc-member--editing { background: var(--iz-surface-subtle); }
.pc-member__row { padding: var(--iz-pad-row); padding-inline: var(--iz-pad-panel); }
.pc-member__who { display: flex; align-items: center; gap: 12px; min-width: 0; }
.pc-member__identity { min-width: 0; }
.pc-member__name-line { display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.pc-member__name { font-size: var(--iz-fs-md); font-weight: 600; color: var(--iz-text); overflow-wrap: anywhere; }
.pc-member__owner { text-transform: none; }
.pc-member__meta { font-size: var(--iz-fs-xs); color: var(--iz-text-secondary); overflow-wrap: anywhere; }
.pc-member__pills { display: flex; flex-wrap: wrap; gap: 4px; min-width: 0; }
/* A long role name wraps inside its pill instead of running out of the column. */
.pc-member__pills .iz-pill, .pc-member__name-line .iz-pill { max-width: 100%; white-space: normal; overflow-wrap: anywhere; }
.pc-member__pills--drascivs { display: none; }
.pc-pill { text-transform: none; }
.pc-member__none { font-size: var(--iz-fs-xs); color: var(--iz-text-secondary); font-style: italic; }
.pc-member__actions { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 6px; min-width: 0; }

/* Cells: a tick where the member holds the responsibility */
.pc-cell { display: flex; align-items: center; justify-content: center; height: 32px; }
.pc-tick { display: inline-flex; align-items: center; justify-content: center; width: 22px; height: 22px; border-radius: 50%; background: var(--iz-accent); color: var(--iz-accent-text); }
.pc-tick--off { background: var(--iz-surface); box-shadow: inset 0 0 0 1.5px var(--iz-border-strong); }
.pc-dot-off { width: 5px; height: 5px; border-radius: 50%; background: var(--iz-border-strong); }
.pc-cell--toggle { width: 100%; min-height: 36px; margin: 0; padding: 0; border: 0; border-radius: var(--iz-radius-sm); background: transparent; cursor: pointer; }
.pc-cell--toggle:hover:not(:disabled) { background: var(--iz-surface-inset); }
.pc-cell--toggle:focus-visible { outline: 2px solid var(--iz-accent); outline-offset: -2px; }
.pc-cell--toggle:disabled { cursor: default; opacity: 0.6; }

.pc-member__editor { display: flex; flex-direction: column; gap: 12px; padding: 0 var(--iz-pad-panel) var(--iz-pad-card) calc(var(--iz-pad-panel) + 44px); }
.pc-member__editor-hint { margin: 0; font-size: var(--iz-fs-xs); color: var(--iz-text-secondary); }
.pc-member__chat-error { display: flex; padding: 0 var(--iz-pad-panel) var(--iz-pad-card) calc(var(--iz-pad-panel) + 44px); }
.pc-member__editor-drascivs { display: none; }

.pc-members__foot { padding: var(--iz-pad-row); padding-inline: var(--iz-pad-panel); }
.pc-members__count { font-size: var(--iz-fs-sm); color: var(--iz-text-secondary); }
.pc-members__holders { display: flex; justify-content: center; }
.pc-members__holders .iz-pill { min-width: 26px; justify-content: center; }
.pc-members__unassigned { grid-column: span 2; font-size: var(--iz-fs-xs); color: var(--iz-text-secondary); }
.pc-members__empty { padding: 40px var(--iz-pad-panel); text-align: center; font-size: var(--iz-fs-md); color: var(--iz-text-secondary); }

.pc-tone--1 { background: var(--iz-cat-1-bg); color: var(--iz-cat-1-text); }
.pc-tone--2 { background: var(--iz-cat-2-bg); color: var(--iz-cat-2-text); }
.pc-tone--3 { background: var(--iz-cat-3-bg); color: var(--iz-cat-3-text); }
.pc-tone--4 { background: var(--iz-cat-4-bg); color: var(--iz-cat-4-text); }
.pc-tone--5 { background: var(--iz-cat-5-bg); color: var(--iz-cat-5-text); }

@media (max-width: 800px) {
	.pc-member-add__grid { grid-template-columns: minmax(0, 1fr); }
}

/* Under 1120px the eight columns (180 + 8 × 58 + 130 + about 200 for the
   actions, gaps and padding) do not fit: each member becomes a card with pills, as before. */
@container pc-members (max-width: 1120px) {
	.pc-members__head { display: none; }
	.pc-members__grid { grid-template-columns: minmax(0, 1fr) auto; row-gap: 8px; }
	.pc-member__row { padding-inline: var(--iz-pad-card); }
	.pc-member__who { grid-column: 1; grid-row: 1; }
	.pc-member__actions { grid-column: 2; grid-row: 1; }
	.pc-cell { display: none; }
	.pc-member__pills { grid-column: 1 / -1; padding-inline-start: 44px; }
	.pc-member__pills--drascivs { display: flex; }
	.pc-member__actions .iz-btn { min-height: 36px; }
	.pc-member__editor { padding-inline: var(--iz-pad-card); }
	.pc-member__chat-error { padding-inline: var(--iz-pad-card); }
	.pc-member__editor-hint { display: none; }
	.pc-member__editor-drascivs { display: flex; }
	.pc-members__foot { display: flex; flex-wrap: wrap; gap: 4px 12px; padding-inline: var(--iz-pad-card); }
	.pc-members__count-hint, .pc-members__holders { display: none; }
}

/* On a phone the buttons take their own line under the roles, so the name
   keeps the card's width instead of breaking a letter per line. */
@container pc-members (max-width: 600px) {
	.pc-members__grid { grid-template-columns: minmax(0, 1fr); }
	.pc-member__actions { grid-column: 1; grid-row: auto; flex-wrap: wrap; justify-content: flex-start; padding-inline-start: 44px; }
}
</style>
