<template>
	<div class="project-notes-list">
		<div class="project-notes-list__header">
			<div class="project-notes-list__main-tabs">
				<button
					type="button"
					class="project-notes-list__main-tab"
					:class="{ 'project-notes-list__main-tab--active': mainTab === 'project' }"
					@click="switchMainTab('project')">
					<FileDocumentOutline :size="18" />
					<span>{{ t('Project Notes') }}</span>
				</button>
				<button
					type="button"
					class="project-notes-list__main-tab"
					:class="{ 'project-notes-list__main-tab--active': mainTab === 'cards' }"
					@click="switchMainTab('cards')">
					<CardTextOutline :size="18" />
					<span>{{ t('Card Notes') }}</span>
				</button>
				<button
					v-if="talkConversationToken || eligibleDirectMembers.length > 0"
					type="button"
					class="project-notes-list__main-tab"
					:class="{ 'project-notes-list__main-tab--active': mainTab === 'chat' }"
					@click="switchMainTab('chat')">
					<ChatOutline :size="18" />
					<span>{{ tc('Chat', 'tab') }}</span>
				</button>
				<button
					type="button"
					class="project-notes-list__main-tab"
					:class="{ 'project-notes-list__main-tab--active': mainTab === 'milestones' }"
					@click="switchMainTab('milestones')">
					<FlagOutline :size="18" />
					<span>{{ t('Milestones') }}</span>
				</button>
			</div>
			<div class="project-notes-list__actions">
				<NcButton
					type="secondary"
					:disabled="loading || directChatLoading"
					@click="refreshNotes">
					<template #icon>
						<Refresh :size="20" />
					</template>
					{{ t('Refresh') }}
				</NcButton>
				<NcButton
					v-if="mainTab === 'project'"
					type="secondary"
					:disabled="!canCreateNote"
					@click="openCreateModal">
					<template #icon>
						<Plus :size="20" />
					</template>
					{{ t('Add note') }}
				</NcButton>
				<NcButton
					v-if="mainTab === 'chat' && currentTalkUrl"
					type="secondary"
					@click="openTalkChat">
					<template #icon>
						<OpenInNew :size="20" />
					</template>
					{{ t('Open in Talk') }}
				</NcButton>
			</div>
		</div>
		<div v-if="mainTab === 'project'" class="project-notes-list__filters">
			<div class="project-notes-list__sub-tabs">
				<button
					type="button"
					class="project-notes-list__sub-tab"
					:class="{ 'project-notes-list__sub-tab--active': subTab === 'public' }"
					@click="switchSubTab('public')">
					<Earth :size="14" />
					<span>{{ t('Public') }}</span>
				</button>
				<button
					type="button"
					class="project-notes-list__sub-tab"
					:class="{ 'project-notes-list__sub-tab--active': subTab === 'private' }"
					@click="switchSubTab('private')">
					<Lock :size="14" />
					<span>{{ t('Private') }}</span>
				</button>
			</div>
			<label class="project-notes-list__type-filter">
				<span>{{ t('Note type') }}</span>
				<select v-model="noteTypeFilter">
					<option value="">
						{{ t('All note types') }}
					</option>
					<option v-for="type in noteTypeOptions" :key="type.value" :value="type.value">
						{{ type.label }}
					</option>
				</select>
			</label>
		</div>
		<div v-if="mainTab === 'cards'" class="project-notes-list__sub-tabs">
			<button
				type="button"
				class="project-notes-list__sub-tab"
				:class="{ 'project-notes-list__sub-tab--active': cardSubTab === 'notes' }"
				@click="switchCardSubTab('notes')">
				<CardTextOutline :size="14" />
				<span>{{ t('Notes') }}</span>
			</button>
			<button
				type="button"
				class="project-notes-list__sub-tab"
				:class="{ 'project-notes-list__sub-tab--active': cardSubTab === 'comments' }"
				@click="switchCardSubTab('comments')">
				<CommentOutline :size="14" />
				<span>{{ t('Comments') }}</span>
			</button>
		</div>
		<div v-if="mainTab === 'chat'" class="project-notes-list__sub-tabs">
			<button
				v-if="talkConversationToken"
				type="button"
				class="project-notes-list__sub-tab"
				:class="{ 'project-notes-list__sub-tab--active': chatSubTab === 'team' }"
				@click="switchChatSubTab('team')">
				<AccountMultiple :size="14" />
				<span>{{ t('Team Chat') }}</span>
			</button>
			<button
				type="button"
				class="project-notes-list__sub-tab"
				:class="{ 'project-notes-list__sub-tab--active': chatSubTab === 'direct' }"
				@click="switchChatSubTab('direct')">
				<Account :size="14" />
				<span>{{ t('Direct Chats') }}</span>
				<span v-if="existingDirectChatCount" class="project-notes-list__tab-badge">
					{{ existingDirectChatCount }}
				</span>
			</button>
		</div>

		<ProjectMilestones v-if="mainTab === 'milestones'" ref="milestones" :project-id="projectId" />

		<div v-else-if="loading" class="project-notes-list__loading">
			<NcLoadingIcon :size="48" />
			<span>{{ t('Loading your notes...') }}</span>
		</div>

		<div v-else-if="mainTab === 'cards' && cardSubTab === 'comments' && comments.length === 0" class="project-notes-list__empty">
			<div class="project-notes-list__empty-icon-wrapper">
				<CommentOutline :size="64" />
			</div>
			<p class="project-notes-list__empty-title">
				{{ emptyTitle }}
			</p>
			<p class="project-notes-list__empty-subtitle">
				{{ emptySubtitle }}
			</p>
		</div>

		<div v-else-if="mainTab === 'cards' && cardSubTab === 'comments'" class="project-notes-list__comments-list">
			<div
				v-for="comment in comments"
				:key="comment.id"
				class="project-notes-list__comment-item">
				<div class="project-notes-list__comment-header">
					<div class="project-notes-list__comment-author">
						<div class="project-notes-list__author-avatar" :title="comment.actorId">
							{{ comment.actorDisplayName ? comment.actorDisplayName.charAt(0).toUpperCase() : '?' }}
						</div>
						<span class="project-notes-list__author-name">{{ comment.actorDisplayName }}</span>
					</div>
					<span class="project-notes-list__comment-date">
						{{ formatDate(comment.createdAt) }}
					</span>
				</div>
				<div class="project-notes-list__comment-body">
					<p class="project-notes-list__comment-message">
						{{ comment.message }}
					</p>
				</div>
				<div class="project-notes-list__comment-footer">
					<span class="project-notes-list__comment-type">
						{{ noteTypeLabel(comment.noteType) }}
					</span>
					<span
						class="project-notes-list__comment-card-badge"
						@click.stop="openCardDetailByCardId(comment.cardId, comment.cardTitle)">
						<CardTextOutline :size="12" />
						{{ comment.cardTitle }}
					</span>
				</div>
			</div>
		</div>

		<!-- Team Chat empty state -->
		<div v-else-if="mainTab === 'chat' && chatSubTab === 'team' && chatMessages.length === 0 && !loading" class="project-notes-list__empty">
			<div class="project-notes-list__empty-icon-wrapper">
				<ChatOutline :size="64" />
			</div>
			<p class="project-notes-list__empty-title">
				{{ t('No chat messages yet') }}
			</p>
			<p class="project-notes-list__empty-subtitle">
				{{ t('Messages from the project\'s group chat will appear here') }}
			</p>
		</div>

		<!-- Team Chat message list -->
		<div v-else-if="mainTab === 'chat' && chatSubTab === 'team'" class="project-notes-list__chat-list">
			<ChatMessage
				v-for="msg in chatMessages"
				:key="msg.id"
				:message="msg"
				:current-user-id="currentUserId"
				:format-date="formatDate" />
			<div v-if="chatHasMore" class="project-notes-list__chat-load-more">
				<NcButton
					type="secondary"
					:disabled="loading"
					@click="loadMoreChatMessages">
					<template #icon>
						<ChevronDown :size="20" />
					</template>
					{{ t('Load older messages') }}
				</NcButton>
			</div>
		</div>

		<!-- Direct Chat: 2-Pane Split View -->
		<div v-else-if="mainTab === 'chat' && chatSubTab === 'direct'" class="project-notes-list__direct-layout">
			<div v-if="eligibleDirectMembers.length === 0" class="project-notes-list__empty project-notes-list__direct-empty-full">
				<div class="project-notes-list__empty-icon-wrapper">
					<AccountMultiple :size="64" />
				</div>
				<p class="project-notes-list__empty-title">
					{{ t('No other project members') }}
				</p>
				<p class="project-notes-list__empty-subtitle">
					{{ t('Add more members to this project to start a 1:1 direct chat.') }}
				</p>
			</div>

			<template v-else>
				<!-- Left Sidebar: Member List -->
				<aside
					class="project-notes-list__direct-sidebar"
					:class="{ 'project-notes-list__direct-sidebar--hidden-mobile': Boolean(selectedDirectMemberId) }">
					<div class="project-notes-list__direct-sidebar-header">
						<div class="project-notes-list__direct-search-box">
							<Magnify :size="16" class="project-notes-list__direct-search-icon" />
							<input
								v-model="directMemberFilter"
								type="text"
								class="project-notes-list__direct-search-input"
								:placeholder="t('Filter members...')"
								:aria-label="t('Filter members')">
							<button
								v-if="directMemberFilter"
								type="button"
								class="project-notes-list__direct-search-clear"
								:title="t('Clear filter')"
								@click="directMemberFilter = ''">
								&times;
							</button>
						</div>
					</div>

					<div class="project-notes-list__direct-sidebar-list">
						<div
							v-for="member in filteredDirectMembers"
							:key="member.id"
							class="project-notes-list__direct-sidebar-item"
							:class="{
								'project-notes-list__direct-sidebar-item--active': selectedDirectMemberId && String(member.id).toLowerCase() === String(selectedDirectMemberId).toLowerCase(),
							}"
							@click="selectDirectMember(member)">
							<div class="project-notes-list__direct-avatar">
								{{ (member.displayName || member.id).charAt(0).toUpperCase() }}
							</div>
							<div class="project-notes-list__direct-info">
								<div class="project-notes-list__direct-name-row">
									<span class="project-notes-list__direct-name" :title="member.displayName || member.id">
										{{ member.displayName || member.id }}
									</span>
									<span
										v-if="hasDirectChat(member.id)"
										class="project-notes-list__direct-chat-badge"
										:title="t('Active conversation')">
										{{ tc('Chat', 'tab') }}
									</span>
								</div>
								<span class="project-notes-list__direct-meta">@{{ member.id }}</span>
							</div>
						</div>

						<div v-if="filteredDirectMembers.length === 0" class="project-notes-list__direct-sidebar-empty">
							{{ t('No members match "{filter}"', { filter: directMemberFilter }) }}
						</div>
					</div>
				</aside>

				<!-- Right Pane: Active Chat / Messages -->
				<main
					class="project-notes-list__direct-main"
					:class="{ 'project-notes-list__direct-main--hidden-mobile': !selectedDirectMemberId }">
					<div v-if="selectedDirectMemberId" class="project-notes-list__direct-chat-wrapper">
						<div class="project-notes-list__direct-active-header">
							<button
								type="button"
								class="project-notes-list__back-btn project-notes-list__back-btn--mobile-only"
								:title="t('Back to member list')"
								@click="clearSelectedDirectMember">
								<ChevronLeft :size="20" />
								<span>{{ t('Members') }}</span>
							</button>
							<div v-if="selectedDirectMember" class="project-notes-list__direct-active-user">
								<div class="project-notes-list__chat-avatar">
									{{ (selectedDirectMember.displayName || selectedDirectMember.id).charAt(0).toUpperCase() }}
								</div>
								<div class="project-notes-list__direct-active-meta">
									<span class="project-notes-list__direct-active-name">{{ selectedDirectMember.displayName || selectedDirectMember.id }}</span>
									<span class="project-notes-list__direct-active-sub">{{ t('Direct chat • @{id}', { id: selectedDirectMember.id }) }}</span>
								</div>
							</div>
							<div class="project-notes-list__direct-active-actions">
								<NcButton
									v-if="directChatTalkUrl"
									type="tertiary"
									@click="openTalkChat">
									<template #icon>
										<OpenInNew :size="18" />
									</template>
									{{ t('Open in Talk') }}
								</NcButton>
							</div>
						</div>

						<div v-if="directChatLoading && directChatMessages.length === 0" class="project-notes-list__loading">
							<NcLoadingIcon :size="36" />
							<span>{{ t('Loading conversation...') }}</span>
						</div>

						<div v-else-if="directChatError" class="project-notes-list__empty">
							<p class="project-notes-list__empty-title">
								{{ t('Failed to load direct chat') }}
							</p>
							<p class="project-notes-list__empty-subtitle">
								{{ directChatError }}
							</p>
							<NcButton type="secondary" @click="selectDirectMember(selectedDirectMember)">
								{{ t('Retry') }}
							</NcButton>
						</div>

						<div v-else-if="directChatMessages.length === 0" class="project-notes-list__empty">
							<div class="project-notes-list__empty-icon-wrapper">
								<ChatOutline :size="64" />
							</div>
							<p class="project-notes-list__empty-title">
								{{ t('No messages yet with {name}', { name: selectedDirectMember ? (selectedDirectMember.displayName || selectedDirectMember.id) : t('this member') }) }}
							</p>
							<p class="project-notes-list__empty-subtitle">
								{{ t('Messages sent in Talk for this project will appear here. Click "Open in Talk" to start messaging!') }}
							</p>
							<NcButton
								v-if="directChatTalkUrl"
								type="primary"
								@click="openTalkChat">
								<template #icon>
									<OpenInNew :size="20" />
								</template>
								{{ t('Open in Talk') }}
							</NcButton>
						</div>

						<div v-else class="project-notes-list__chat-list project-notes-list__direct-message-list">
							<ChatMessage
								v-for="msg in directChatMessages"
								:key="msg.id"
								:message="msg"
								:current-user-id="currentUserId"
								:format-date="formatDate" />
							<div v-if="directChatHasMore" class="project-notes-list__chat-load-more">
								<NcButton
									type="secondary"
									:disabled="directChatLoading"
									@click="loadMoreDirectChatMessages">
									<template #icon>
										<ChevronDown :size="20" />
									</template>
									{{ t('Load older messages') }}
								</NcButton>
							</div>
						</div>
					</div>

					<!-- Direct Chat: No Member Selected Placeholder (Right Pane) -->
					<div v-else class="project-notes-list__empty project-notes-list__direct-placeholder">
						<div class="project-notes-list__empty-icon-wrapper">
							<Account :size="64" />
						</div>
						<p class="project-notes-list__empty-title">
							{{ t('Select a member to chat') }}
						</p>
						<p class="project-notes-list__empty-subtitle">
							{{ t('Choose a project member from the list on the left to view messages or start a conversation.') }}
						</p>
					</div>
				</main>
			</template>
		</div>

		<div v-else-if="notes.length === 0" class="project-notes-list__empty">
			<div class="project-notes-list__empty-icon-wrapper">
				<FileDocumentOutline :size="64" />
			</div>
			<p class="project-notes-list__empty-title">
				{{ emptyTitle }}
			</p>
			<p class="project-notes-list__empty-subtitle">
				{{ emptySubtitle }}
			</p>
		</div>

		<div v-else class="project-notes-list__grid">
			<div
				v-for="note in notes"
				:key="note.id"
				class="project-notes-list__note-card"
				@click="note.visibility === 'card' ? openCardDetail(note) : openEditModal(note)">
				<div class="project-notes-list__note-header">
					<div class="project-notes-list__note-title-group">
						<h4 class="project-notes-list__note-title">
							{{ note.title }}
						</h4>
						<span class="project-notes-list__note-date">
							{{ formatDate(note.updatedAt) }}
						</span>
					</div>
					<div v-if="note.visibility !== 'card'" class="project-notes-list__note-actions">
						<button
							type="button"
							class="project-notes-list__action-btn"
							:title="t('Delete')"
							@click.stop="confirmDelete(note)">
							<Delete :size="18" />
						</button>
					</div>
				</div>
				<div class="project-notes-list__note-content">
					<p class="project-notes-list__note-preview">
						{{ getPreview(note.content) }}
					</p>
				</div>
				<div class="project-notes-list__note-footer">
					<div class="project-notes-list__note-author">
						<div class="project-notes-list__author-avatar" :title="note.userId">
							{{ note.userId ? note.userId.charAt(0).toUpperCase() : '?' }}
						</div>
						<span class="project-notes-list__author-name">{{ note.visibility === 'card' ? t('Card #{id}', { id: note.cardId }) : note.userId }}</span>
					</div>
					<div v-if="note.visibility === 'card'" class="project-notes-list__note-type project-notes-list__note-type--card">
						<CardTextOutline :size="14" />
						<span>{{ n('%n note', '%n notes', note.cardNoteCount) }}</span>
					</div>
					<div v-else class="project-notes-list__note-badges">
						<div class="project-notes-list__note-visibility" :class="`project-notes-list__note-visibility--${note.visibility}`">
							<Earth v-if="note.visibility === 'public'" :size="14" />
							<Lock v-else :size="14" />
							<span>{{ visibilityLabel(note.visibility) }}</span>
						</div>
						<div class="project-notes-list__note-type project-notes-list__note-type--semantic">
							<span>{{ noteTypeLabel(note.noteType) }}</span>
						</div>
					</div>
				</div>
			</div>
		</div>

		<div v-if="totalPages > 1 && mainTab !== 'milestones'" class="project-notes-list__pagination">
			<NcButton
				type="secondary"
				:disabled="currentPage <= 1"
				@click="previousPage">
				<template #icon>
					<ChevronLeft :size="20" />
				</template>
				{{ t('Previous') }}
			</NcButton>
			<span class="project-notes-list__pagination-info">
				{{ t('Page {page} of {total}', { page: currentPage, total: totalPages }) }}
			</span>
			<NcButton
				type="secondary"
				:disabled="currentPage >= totalPages"
				@click="nextPage">
				{{ t('Next') }}
				<template #icon>
					<ChevronRight :size="20" />
				</template>
			</NcButton>
		</div>

		<CreateNoteModal
			:show="showCreateModal"
			:project-id="projectId"
			:visibility="subTab"
			@close="closeCreateModal"
			@created="onNoteCreated" />

		<CreateNoteModal
			v-if="editingNote"
			:show="showEditModal"
			:project-id="projectId"
			:note="editingNote"
			:visibility="editingNote.visibility"
			@close="closeEditModal"
			@updated="onNoteUpdated" />

		<CardDetailModal
			:show="showCardDetail"
			:card="viewingCard"
			@close="closeCardDetail" />
	</div>
</template>

<script>
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import Account from 'vue-material-design-icons/Account.vue'
import AccountMultiple from 'vue-material-design-icons/AccountMultiple.vue'
import Chat from 'vue-material-design-icons/Chat.vue'
import Earth from 'vue-material-design-icons/Earth.vue'
import Lock from 'vue-material-design-icons/Lock.vue'
import Plus from 'vue-material-design-icons/Plus.vue'
import Refresh from 'vue-material-design-icons/Refresh.vue'
import Delete from 'vue-material-design-icons/Delete.vue'
import ChevronLeft from 'vue-material-design-icons/ChevronLeft.vue'
import ChevronRight from 'vue-material-design-icons/ChevronRight.vue'
import ChevronDown from 'vue-material-design-icons/ChevronDown.vue'
import FileDocumentOutline from 'vue-material-design-icons/FileDocumentOutline.vue'
import CardTextOutline from 'vue-material-design-icons/CardTextOutline.vue'
import CommentOutline from 'vue-material-design-icons/CommentOutline.vue'
import ChatOutline from 'vue-material-design-icons/ChatOutline.vue'
import OpenInNew from 'vue-material-design-icons/OpenInNew.vue'
import Magnify from 'vue-material-design-icons/Magnify.vue'
import FlagOutline from 'vue-material-design-icons/FlagOutline.vue'
import CreateNoteModal from './CreateNoteModal.vue'
import CardDetailModal from './CardDetailModal.vue'
import ChatMessage from './ProjectChat/ChatMessage.vue'
import ProjectMilestones from '../new/ProjectMilestones.vue'
import { ProjectsService } from '../Services/projects.js'
import { NOTE_TYPES, noteTypeLabel } from '../constants/note-types.js'
import { t, n, tc, locale } from '../new/l10n.mjs'

const projectsService = ProjectsService.getInstance()

export default {
	name: 'ProjectNotesList',
	components: {
		Account,
		AccountMultiple,
		Chat,
		NcButton,
		NcLoadingIcon,
		Earth,
		Lock,
		Plus,
		Refresh,
		Delete,
		ChevronLeft,
		ChevronRight,
		ChevronDown,
		FileDocumentOutline,
		CardTextOutline,
		CommentOutline,
		ChatOutline,
		OpenInNew,
		Magnify,
		FlagOutline,
		ProjectMilestones,
		CreateNoteModal,
		CardDetailModal,
		ChatMessage,
	},
	props: {
		projectId: {
			type: Number,
			required: true,
		},
		talkConversationToken: {
			type: String,
			default: '',
		},
		talkUrl: {
			type: String,
			default: '',
		},
		members: {
			type: Array,
			default: () => [],
		},
		currentUserId: {
			type: String,
			default: '',
		},
		targetDirectUser: {
			type: Object,
			default: null,
		},
	},
	data() {
		return {
			loading: true,
			mainTab: 'project',
			subTab: 'public',
			noteTypeFilter: '',
			cardSubTab: 'notes',
			chatSubTab: 'team',
			selectedDirectMemberId: '',
			directMemberFilter: '',
			existingDirectChats: [],
			directChatRequestId: 0,
			directChatMessages: [],
			directChatHasMore: false,
			directChatOffset: 0,
			directChatTalkUrl: '',
			directChatLoading: false,
			directChatError: '',
			directChatSummary: null,
			notes: [],
			comments: [],
			chatMessages: [],
			chatHasMore: false,
			chatOffset: 0,
			totalCount: 0,
			currentPage: 1,
			perPage: 12,
			privateAvailable: false,
			showCreateModal: false,
			showEditModal: false,
			editingNote: null,
			showCardDetail: false,
			viewingCard: null,
		}
	},
	computed: {
		totalPages() {
			return Math.ceil(this.totalCount / this.perPage) || 1
		},
		canCreateNote() {
			if (this.mainTab === 'cards') {
				return false
			}
			if (this.subTab === 'public') {
				return true
			}
			return this.privateAvailable
		},
		noteTypeOptions() {
			return NOTE_TYPES
		},
		emptyTitle() {
			if (this.mainTab === 'cards' && this.cardSubTab === 'comments') {
				return t('No comments found')
			}
			if (this.mainTab === 'cards') {
				return t('No cards found')
			}
			if (this.subTab === 'private' && !this.canCreateNote) {
				return t('Private notes are not available')
			}
			return this.subTab === 'private' ? t('No private notes yet') : t('No public notes yet')
		},
		emptySubtitle() {
			if (this.mainTab === 'cards' && this.cardSubTab === 'comments') {
				return t('No one has commented on any cards in this project yet')
			}
			if (this.mainTab === 'cards') {
				return t('This project does not have any visible cards in its deck board yet')
			}
			if (this.subTab === 'private' && !this.canCreateNote) {
				return t('Private notes are not available for this project')
			}
			return t('Create your first note to start documenting this project')
		},
		eligibleDirectMembers() {
			const myId = String(this.currentUserId || '').trim().toLowerCase()
			if (!Array.isArray(this.members)) return []
			const existingIds = new Set(this.existingDirectChats.map(chat => String(chat?.otherUser?.id || '').toLowerCase()))
			const members = this.members.filter(m => {
				const mId = String(m?.id || '').trim().toLowerCase()
				return mId !== '' && mId !== myId
			})
			return members.sort((a, b) => {
				const aHasChat = existingIds.has(String(a.id).toLowerCase())
				const bHasChat = existingIds.has(String(b.id).toLowerCase())
				return Number(bHasChat) - Number(aHasChat)
			})
		},
		filteredDirectMembers() {
			const query = (this.directMemberFilter || '').trim().toLowerCase()
			if (!query) {
				return this.eligibleDirectMembers
			}
			return this.eligibleDirectMembers.filter(m => {
				const name = String(m?.displayName || '').toLowerCase()
				const id = String(m?.id || '').toLowerCase()
				const email = String(m?.email || '').toLowerCase()
				return name.includes(query) || id.includes(query) || email.includes(query)
			})
		},
		existingDirectChatCount() {
			return this.existingDirectChats.length
		},
		selectedDirectMember() {
			if (!this.selectedDirectMemberId) return null
			const found = this.eligibleDirectMembers.find(m => String(m.id).toLowerCase() === String(this.selectedDirectMemberId).toLowerCase())
			if (found) return found
			if (this.targetDirectUser && String(this.targetDirectUser.id).toLowerCase() === String(this.selectedDirectMemberId).toLowerCase()) {
				return this.targetDirectUser
			}
			return { id: this.selectedDirectMemberId, displayName: this.selectedDirectMemberId }
		},
		currentTalkUrl() {
			if (this.mainTab !== 'chat') return ''
			if (this.chatSubTab === 'direct') {
				return this.directChatTalkUrl || ''
			}
			return this.talkUrl || ''
		},
	},
	watch: {
		projectId: {
			immediate: true,
			handler(newId) {
				if (newId) {
					this.directChatRequestId++
					this.chatOffset = 0
					this.chatMessages = []
					this.chatHasMore = false
					this.directChatMessages = []
					this.directChatOffset = 0
					this.directChatHasMore = false
					this.directChatTalkUrl = ''
					this.directChatSummary = null
					this.directChatError = ''
					this.selectedDirectMemberId = ''
					this.directMemberFilter = ''
					this.existingDirectChats = []
					this.loadNotes(1)
					this.loadDirectChats()
				}
			},
		},
		targetDirectUser: {
			immediate: true,
			handler(user) {
				if (user && user.id) {
					this.mainTab = 'chat'
					this.chatSubTab = 'direct'
					this.selectDirectMember(user)
				}
			},
		},
		members: {
			handler() {
				if (this.mainTab === 'chat' && this.chatSubTab === 'direct') {
					this.maybeAutoSelectDirectMember()
				}
			},
		},
		mainTab() {
			// The milestones load themselves (ProjectMilestones).
			if (this.mainTab === 'milestones') {
				this.loading = false
				return
			}
			if (this.mainTab === 'chat') {
				if (this.chatSubTab === 'team') {
					this.loadChatMessages()
				} else {
					this.loading = false
					this.$nextTick(() => {
						this.maybeAutoSelectDirectMember()
					})
				}
			} else {
				this.loadNotes(1)
			}
		},
		subTab() {
			if (this.mainTab === 'project') {
				this.loadNotes(1)
			}
		},
		noteTypeFilter() {
			this.loadNotes(1)
		},
		cardSubTab() {
			if (this.mainTab === 'cards') {
				this.loadNotes(1)
			}
		},
	},
	methods: {
		t,
		n,
		tc,
		noteTypeLabel,
		// The stored visibility code, worded; an unknown code is shown as it is.
		visibilityLabel(visibility) {
			switch (visibility) {
			case 'public': return t('Public')
			case 'private': return t('Private')
			case 'card': return t('Task')
			default: return visibility
			}
		},
		async loadNotes(page) {
			this.loading = true
			this.currentPage = page

			// Load card comments
			if (this.mainTab === 'cards' && this.cardSubTab === 'comments') {
				try {
					const result = await projectsService.listCardComments(this.projectId, {
						page,
						limit: this.perPage,
					})
					if (result) {
						this.comments = result.comments || []
						this.totalCount = result.total || 0
					}
				} catch (error) {
					console.error('Failed to load card comments:', error)
				} finally {
					this.loading = false
				}
				return
			}

			// Load notes (project or card)
			const visibility = this.mainTab === 'cards' ? 'cards' : this.subTab
			try {
				const result = await projectsService.listNotes(this.projectId, {
					visibility,
					noteType: this.mainTab === 'project' ? this.noteTypeFilter : undefined,
					page,
					limit: this.perPage,
				})
				if (result) {
					this.notes = result.notes || []
					this.totalCount = result.total || 0
					this.privateAvailable = result.private_available || false
				}
			} catch (error) {
				console.error('Failed to load notes:', error)
			} finally {
				this.loading = false
			}
		},
		refreshNotes() {
			if (this.mainTab === 'milestones') {
				this.$refs.milestones?.refresh()
				return
			}
			if (this.mainTab === 'chat') {
				if (this.chatSubTab === 'direct' && this.selectedDirectMemberId) {
					this.selectDirectMember(this.selectedDirectMember)
				} else {
					this.chatOffset = 0
					this.chatMessages = []
					this.chatHasMore = false
					this.loadChatMessages()
				}
			} else {
				this.loadNotes(this.currentPage)
			}
		},
		switchMainTab(tab) {
			if (this.mainTab !== tab) {
				this.mainTab = tab
				if (tab === 'chat' && !this.talkConversationToken) {
					this.chatSubTab = 'direct'
				}
			}
		},
		switchSubTab(tab) {
			if (this.subTab !== tab) {
				this.subTab = tab
			}
		},
		switchCardSubTab(tab) {
			if (this.cardSubTab !== tab) {
				this.cardSubTab = tab
			}
		},
		switchChatSubTab(tab) {
			if (this.chatSubTab !== tab) {
				this.chatSubTab = tab
				if (tab === 'team' && this.chatMessages.length === 0) {
					this.loadChatMessages()
				} else if (tab === 'direct') {
					this.$nextTick(() => {
						this.maybeAutoSelectDirectMember()
					})
				}
			}
		},
		async selectDirectMember(member) {
			if (!member || !member.id) return
			const projectId = this.projectId
			const memberId = String(member.id)
			const requestId = ++this.directChatRequestId
			this.selectedDirectMemberId = memberId
			this.directChatLoading = true
			this.directChatError = ''
			this.directChatMessages = []
			this.directChatOffset = 0
			this.directChatHasMore = false
			this.directChatTalkUrl = ''
			this.directChatSummary = null

			try {
				const chat = await projectsService.getOrCreateDirectChat(projectId, memberId)
				if (!this.isCurrentDirectChatRequest(requestId, projectId, memberId)) return
				if (chat) {
					this.directChatSummary = chat
					this.directChatTalkUrl = chat.talkUrl || ''
					this.loadDirectChats()
				}
				const result = await projectsService.getDirectChatMessages(projectId, memberId, {
					limit: this.perPage,
					offset: 0,
				})
				if (!this.isCurrentDirectChatRequest(requestId, projectId, memberId)) return
				if (result) {
					this.directChatMessages = result.messages || []
					this.directChatHasMore = result.hasMore || false
					this.directChatOffset = Number(result.nextOffset) || 0
				}
			} catch (err) {
				if (!this.isCurrentDirectChatRequest(requestId, projectId, memberId)) return
				console.error('Failed to load direct chat:', err)
				this.directChatError = err?.response?.data?.message || err?.message || t('Could not open direct chat')
			} finally {
				if (this.isCurrentDirectChatRequest(requestId, projectId, memberId)) {
					this.directChatLoading = false
				}
			}
		},
		isCurrentDirectChatRequest(requestId, projectId, memberId) {
			return requestId === this.directChatRequestId
				&& projectId === this.projectId
				&& memberId.toLowerCase() === String(this.selectedDirectMemberId).toLowerCase()
		},
		async loadDirectChats() {
			const projectId = this.projectId
			const chats = await projectsService.listDirectChats(projectId)
			if (projectId === this.projectId) {
				this.existingDirectChats = chats
				if (this.mainTab === 'chat' && this.chatSubTab === 'direct') {
					this.maybeAutoSelectDirectMember()
				}
			}
		},
		maybeAutoSelectDirectMember() {
			if (this.selectedDirectMemberId) return
			if (this.eligibleDirectMembers && this.eligibleDirectMembers.length > 0) {
				if (typeof window !== 'undefined' && window.innerWidth < 768) {
					return
				}
				this.selectDirectMember(this.eligibleDirectMembers[0])
			}
		},
		hasDirectChat(memberId) {
			if (!memberId) return false
			const mId = String(memberId).toLowerCase()
			return this.existingDirectChats.some(chat => String(chat?.otherUser?.id || '').toLowerCase() === mId)
		},
		clearSelectedDirectMember() {
			this.directChatRequestId++
			this.selectedDirectMemberId = ''
			this.directChatMessages = []
			this.directChatOffset = 0
			this.directChatHasMore = false
			this.directChatTalkUrl = ''
			this.directChatSummary = null
			this.directChatError = ''
			this.$emit('clear-target-direct-user')
		},
		async loadMoreDirectChatMessages() {
			if (this.directChatLoading || !this.selectedDirectMemberId) return
			const requestId = this.directChatRequestId
			const projectId = this.projectId
			const memberId = String(this.selectedDirectMemberId)
			this.directChatLoading = true
			try {
				const result = await projectsService.getDirectChatMessages(projectId, memberId, {
					limit: this.perPage,
					offset: this.directChatOffset,
				})
				if (!this.isCurrentDirectChatRequest(requestId, projectId, memberId)) return
				if (result) {
					this.directChatMessages = [...this.directChatMessages, ...(result.messages || [])]
					this.directChatHasMore = result.hasMore || false
					this.directChatOffset = Number(result.nextOffset) || this.directChatOffset
				}
			} catch (err) {
				if (this.isCurrentDirectChatRequest(requestId, projectId, memberId)) {
					console.error('Failed to load more direct chat messages:', err)
				}
			} finally {
				if (this.isCurrentDirectChatRequest(requestId, projectId, memberId)) {
					this.directChatLoading = false
				}
			}
		},
		async loadChatMessages() {
			this.loading = true
			try {
				const result = await projectsService.getChatMessages(this.projectId, {
					limit: this.perPage,
					offset: 0,
				})
				if (result) {
					this.chatMessages = result.messages || []
					this.chatHasMore = result.hasMore || false
					this.chatOffset = Number(result.nextOffset) || 0
				}
			} catch (error) {
				console.error('Failed to load chat messages:', error)
			} finally {
				this.loading = false
			}
		},
		async loadMoreChatMessages() {
			if (this.loading) return
			this.loading = true
			try {
				const result = await projectsService.getChatMessages(this.projectId, {
					limit: this.perPage,
					offset: this.chatOffset,
				})
				if (result) {
					this.chatMessages = [...this.chatMessages, ...(result.messages || [])]
					this.chatHasMore = result.hasMore || false
					this.chatOffset = Number(result.nextOffset) || this.chatOffset
				}
			} catch (error) {
				console.error('Failed to load more chat messages:', error)
			} finally {
				this.loading = false
			}
		},
		openTalkChat() {
			const url = this.currentTalkUrl || this.talkUrl
			if (url) {
				window.open(url, '_blank', 'noopener')
			}
		},
		previousPage() {
			if (this.currentPage > 1) {
				this.loadNotes(this.currentPage - 1)
			}
		},
		nextPage() {
			if (this.currentPage < this.totalPages) {
				this.loadNotes(this.currentPage + 1)
			}
		},
		formatDate(dateString) {
			if (!dateString) return ''
			const date = new Date(dateString)
			const now = new Date()
			const diffDays = Math.floor((now - date) / (1000 * 60 * 60 * 24))

			if (diffDays === 0) {
				const diffHours = Math.floor((now - date) / (1000 * 60 * 60))
				if (diffHours === 0) {
					const diffMinutes = Math.floor((now - date) / (1000 * 60))
					return diffMinutes <= 1 ? t('Just now') : t('{n}m ago', { n: diffMinutes })
				}
				return t('{n}h ago', { n: diffHours })
			}
			if (diffDays === 1) return t('Yesterday')
			if (diffDays < 7) return t('{n}d ago', { n: diffDays })

			return date.toLocaleDateString(locale(), {
				month: 'short',
				day: 'numeric',
				year: date.getFullYear() !== now.getFullYear() ? 'numeric' : undefined,
			})
		},
		getPreview(content) {
			if (!content) return t('No content')
			const plainText = content
				.replace(/<[^>]*>?/gm, ' ')
				.replace(/[#*_`[\]()]/g, '')
				.replace(/\s+/g, ' ')
				.trim()
			return plainText.length > 350 ? plainText.slice(0, 350) + '...' : plainText
		},
		openCreateModal() {
			this.showCreateModal = true
		},
		closeCreateModal() {
			this.showCreateModal = false
		},
		onNoteCreated() {
			this.closeCreateModal()
			this.loadNotes(1)
		},
		openEditModal(note) {
			this.editingNote = note
			this.showEditModal = true
		},
		closeEditModal() {
			this.editingNote = null
			this.showEditModal = false
		},
		onNoteUpdated(updatedNote) {
			const index = this.notes.findIndex(note => note.id === updatedNote.id)
			if (index !== -1) {
				this.$set(this.notes, index, updatedNote)
			}
			this.closeEditModal()
		},
		openCardDetail(note) {
			this.viewingCard = note
			this.showCardDetail = true
		},
		openCardDetailByCardId(cardId, cardTitle) {
			this.viewingCard = {
				id: 'card_' + cardId,
				cardId,
				title: cardTitle,
				content: '',
				visibility: 'card',
				cardNotes: [],
			}
			this.showCardDetail = true
		},
		closeCardDetail() {
			this.viewingCard = null
			this.showCardDetail = false
		},
		async confirmDelete(note) {
			if (!window.confirm(t('Are you sure you want to delete "{title}"?', { title: note.title }))) {
				return
			}

			try {
				await projectsService.deleteNote(this.projectId, note.id)
				const wasLastOnPage = this.notes.length === 1 && this.currentPage > 1
				this.loadNotes(wasLastOnPage ? this.currentPage - 1 : this.currentPage)
			} catch (error) {
				console.error('Failed to delete note:', error)
				alert(t('Failed to delete note. Please try again.'))
			}
		},
	},
}
</script>

<style scoped>
.project-notes-list {
	display: flex;
	flex-direction: column;
	gap: 20px;
	padding-bottom: 12px;
}

.project-notes-list__header {
	display: flex;
	justify-content: space-between;
	align-items: center;
	gap: 32px;
}

.project-notes-list__actions {
	display: flex;
	align-items: center;
	gap: 8px;
	flex-wrap: wrap;
}

.project-notes-list__main-tabs {
	display: flex;
	gap: 4px;
	background: var(--color-background-dark);
	border-radius: 14px;
	padding: 4px;
	flex-shrink: 0;
}

.project-notes-list__main-tab {
	display: flex;
	align-items: center;
	gap: 10px;
	padding: 12px 22px;
	border: none;
	background: transparent;
	color: var(--color-text-lighter);
	font-size: 14px;
	font-weight: 800;
	cursor: pointer;
	border-radius: 11px;
	transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
}

.project-notes-list__main-tab:hover {
	background: var(--color-background-hover);
	color: var(--color-main-text);
}

.project-notes-list__main-tab--active {
	background: var(--color-main-background);
	color: var(--color-main-text);
	box-shadow: 0 4px 12px rgba(0, 0, 0, 0.08);
}

.project-notes-list__sub-tabs {
	display: flex;
	gap: 2px;
	background: var(--color-background-dark);
	border-radius: 10px;
	padding: 3px;
	align-self: flex-start;
}

.project-notes-list__filters {
	display: flex;
	align-items: center;
	gap: 12px;
}

.project-notes-list__type-filter {
	display: flex;
	align-items: center;
	gap: 8px;
	font-size: 12px;
	font-weight: 600;
	color: var(--color-text-lighter);
}

.project-notes-list__type-filter select {
	max-width: 180px;
	padding: 7px 28px 7px 10px;
	border: 1px solid var(--color-border);
	border-radius: 8px;
	background: var(--color-main-background);
	color: var(--color-main-text);
	font: inherit;
}

.project-notes-list__sub-tab {
	display: flex;
	align-items: center;
	gap: 7px;
	padding: 7px 14px;
	border: none;
	background: transparent;
	color: var(--color-text-lighter);
	font-size: 12px;
	font-weight: 600;
	cursor: pointer;
	border-radius: 8px;
	transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
}

.project-notes-list__sub-tab:hover {
	background: var(--color-background-hover);
	color: var(--color-main-text);
}

.project-notes-list__sub-tab--active {
	background: var(--color-main-background);
	color: var(--color-main-text);
	box-shadow: 0 2px 8px rgba(0, 0, 0, 0.06);
}

.project-notes-list__tab-badge {
	display: inline-flex;
	align-items: center;
	justify-content: center;
	min-width: 20px;
	height: 20px;
	padding: 0 6px;
	background: var(--color-primary-element);
	color: var(--color-primary-element-text);
	font-size: 11px;
	font-weight: 800;
	border-radius: 999px;
}

.project-notes-list__loading {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 20px;
	padding: 80px 32px;
	color: var(--color-text-maxcontrast);
	font-weight: 600;
}

.project-notes-list__empty {
	display: flex;
	flex-direction: column;
	align-items: center;
	gap: 20px;
	padding: 80px 40px;
	background: var(--color-background-hover);
	border-radius: 24px;
	text-align: center;
}

.project-notes-list__empty-icon-wrapper {
	position: relative;
	color: var(--color-text-maxcontrast);
	opacity: 0.5;
	margin-bottom: 8px;
}

.project-notes-list__empty-title {
	margin: 0;
	font-size: 22px;
	font-weight: 800;
	color: var(--color-main-text);
}

.project-notes-list__empty-subtitle {
	margin: 0;
	font-size: 15px;
	color: var(--color-text-lighter);
	max-width: 380px;
	line-height: 1.6;
}

.project-notes-list__grid {
	display: grid;
	grid-template-columns: repeat(auto-fill, minmax(340px, 1fr));
	gap: 24px;
}

.project-notes-list__note-card {
	display: flex;
	flex-direction: column;
	background: var(--color-main-background);
	border: 1px solid var(--color-border);
	border-radius: 20px;
	cursor: pointer;
	transition: all 0.3s cubic-bezier(0.4, 0, 0.2, 1);
	overflow: hidden;
	height: 220px;
	position: relative;
}

.project-notes-list__note-card:hover {
	border-color: var(--color-primary-element);
	box-shadow: 0 12px 30px rgba(0, 0, 0, 0.08);
	transform: translateY(-6px);
}

.project-notes-list__note-header {
	display: flex;
	justify-content: space-between;
	align-items: flex-start;
	padding: 20px 20px 14px;
	gap: 12px;
}

.project-notes-list__note-title-group {
	display: flex;
	flex-direction: column;
	gap: 6px;
	min-width: 0;
}

.project-notes-list__note-title {
	margin: 0;
	font-size: 17px;
	font-weight: 800;
	color: var(--color-main-text);
	line-height: 1.3;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.project-notes-list__note-date {
	font-size: 10px;
	font-weight: 700;
	color: var(--color-text-maxcontrast);
	text-transform: uppercase;
	letter-spacing: 0.06em;
}

.project-notes-list__note-content {
	padding: 0 20px;
	flex: 1;
	overflow: hidden;
	position: relative;
}

.project-notes-list__note-content::after {
	content: '';
	position: absolute;
	bottom: 0;
	left: 0;
	right: 0;
	height: 40px;
	background: linear-gradient(transparent, var(--color-main-background));
}

.project-notes-list__note-preview {
	margin: 0;
	font-size: 14px;
	color: var(--color-text-lighter);
	line-height: 1.6;
	display: -webkit-box;
	-webkit-line-clamp: 4;
	-webkit-box-orient: vertical;
	overflow: hidden;
}

.project-notes-list__note-footer {
	display: flex;
	justify-content: space-between;
	align-items: center;
	padding: 14px 20px;
	background: var(--color-background-hover);
	border-top: 1px solid var(--color-border);
}

.project-notes-list__note-author {
	display: flex;
	align-items: center;
	gap: 10px;
	min-width: 0;
}

.project-notes-list__author-avatar {
	width: 26px;
	height: 26px;
	border-radius: 50%;
	background: var(--color-primary-element);
	color: var(--color-primary-element-text);
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: 12px;
	font-weight: 800;
	flex-shrink: 0;
}

.project-notes-list__author-name {
	font-size: 13px;
	font-weight: 600;
	color: var(--color-text-lighter);
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.project-notes-list__note-type {
	display: flex;
	align-items: center;
	gap: 6px;
	font-size: 10px;
	font-weight: 800;
	text-transform: uppercase;
	letter-spacing: 0.06em;
	padding: 4px 8px;
	border-radius: 6px;
}

.project-notes-list__note-badges {
	display: flex;
	align-items: center;
	justify-content: flex-end;
	gap: 6px;
	min-width: 0;
}

.project-notes-list__note-visibility {
	display: flex;
	align-items: center;
	gap: 6px;
	font-size: 10px;
	font-weight: 800;
	text-transform: uppercase;
	letter-spacing: 0.06em;
	padding: 4px 8px;
	border-radius: 6px;
}

.project-notes-list__note-visibility--public {
	color: var(--color-success);
	background: var(--color-success-light);
}

.project-notes-list__note-visibility--private {
	color: var(--color-warning);
	background: var(--color-warning-light);
}

.project-notes-list__note-type--card {
	color: var(--color-primary-element);
	background: var(--color-primary-element-light);
}

.project-notes-list__note-type--semantic {
	color: var(--color-primary-element);
	background: var(--color-primary-element-light);
	max-width: 150px;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.project-notes-list__note-actions {
	display: flex;
	gap: 6px;
	opacity: 0;
	transition: opacity 0.2s ease;
}

.project-notes-list__note-card:hover .project-notes-list__note-actions {
	opacity: 1;
}

.project-notes-list__action-btn {
	display: flex;
	align-items: center;
	justify-content: center;
	width: 32px;
	height: 32px;
	border: 1px solid var(--color-border-dark);
	background: var(--color-main-background);
	color: var(--color-text-lighter);
	cursor: pointer;
	border-radius: 10px;
	transition: all 0.2s ease;
}

.project-notes-list__action-btn:hover {
	background: var(--color-error);
	color: white;
	border-color: var(--color-error);
	box-shadow: 0 4px 10px var(--color-error-light);
}

.project-notes-list__comments-list {
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.project-notes-list__comment-item {
	display: flex;
	flex-direction: column;
	background: var(--color-main-background);
	border: 1px solid var(--color-border);
	border-radius: 16px;
	overflow: hidden;
	transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
}

.project-notes-list__comment-item:hover {
	border-color: var(--color-primary-element);
	box-shadow: 0 4px 12px rgba(0, 0, 0, 0.06);
}

.project-notes-list__comment-header {
	display: flex;
	justify-content: space-between;
	align-items: center;
	padding: 16px 20px 12px;
	gap: 12px;
}

.project-notes-list__comment-author {
	display: flex;
	align-items: center;
	gap: 10px;
	min-width: 0;
}

.project-notes-list__comment-date {
	font-size: 11px;
	font-weight: 600;
	color: var(--color-text-maxcontrast);
	white-space: nowrap;
}

.project-notes-list__comment-body {
	padding: 0 20px 12px;
}

.project-notes-list__comment-message {
	margin: 0;
	font-size: 14px;
	color: var(--color-main-text);
	line-height: 1.6;
	white-space: pre-wrap;
}

.project-notes-list__comment-footer {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 10px;
	padding: 12px 20px;
	background: var(--color-background-hover);
	border-top: 1px solid var(--color-border);
}

.project-notes-list__comment-type {
	display: inline-flex;
	align-items: center;
	max-width: 180px;
	padding: 4px 10px;
	border-radius: 8px;
	background: var(--color-primary-element-light);
	color: var(--color-primary-element);
	font-size: 11px;
	font-weight: 700;
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.project-notes-list__comment-card-badge {
	display: inline-flex;
	align-items: center;
	gap: 6px;
	font-size: 12px;
	font-weight: 700;
	color: var(--color-primary-element);
	background: var(--color-primary-element-light);
	padding: 4px 10px;
	border-radius: 8px;
	cursor: pointer;
	transition: all 0.2s ease;
}

.project-notes-list__comment-card-badge:hover {
	background: var(--color-primary-element);
	color: var(--color-primary-element-text);
}

.project-notes-list__pagination {
	display: flex;
	align-items: center;
	justify-content: center;
	gap: 16px;
	padding: 24px 0 12px;
}

.project-notes-list__pagination-info {
	font-size: 14px;
	font-weight: 600;
	color: var(--color-text-maxcontrast);
}

.project-notes-list__chat-list {
	display: flex;
	flex-direction: column;
	gap: 4px;
	background: var(--color-background-dark);
	border-radius: 20px;
	padding: 16px;
	max-height: 600px;
	overflow-y: auto;
}

.project-notes-list__chat-avatar {
	width: 36px;
	height: 36px;
	border-radius: 50%;
	background: var(--color-primary-element);
	color: var(--color-primary-element-text);
	display: flex;
	align-items: center;
	justify-content: center;
	font-size: 14px;
	font-weight: 800;
	flex-shrink: 0;
}

.project-notes-list__chat-load-more {
	display: flex;
	justify-content: center;
	padding: 12px 0 4px;
}

.project-notes-list__direct-layout {
	display: flex;
	align-items: stretch;
	min-height: 480px;
	background: var(--color-main-background);
	border: 1px solid var(--color-border);
	border-radius: 16px;
	overflow: hidden;
}

.project-notes-list__direct-empty-full {
	width: 100%;
	padding: 48px 16px;
}

.project-notes-list__direct-sidebar {
	width: 290px;
	min-width: 260px;
	max-width: 320px;
	flex-shrink: 0;
	display: flex;
	flex-direction: column;
	border-right: 1px solid var(--color-border);
	background: var(--color-background-dark);
}

.project-notes-list__direct-sidebar-header {
	padding: 12px;
	border-bottom: 1px solid var(--color-border);
}

.project-notes-list__direct-search-box {
	display: flex;
	align-items: center;
	background: var(--color-main-background);
	border: 1px solid var(--color-border);
	border-radius: 10px;
	padding: 6px 10px;
	gap: 6px;
	transition: border-color 0.15s ease;
}

.project-notes-list__direct-search-box:focus-within {
	border-color: var(--color-primary-element);
}

.project-notes-list__direct-search-icon {
	color: var(--color-text-maxcontrast);
	flex-shrink: 0;
}

.project-notes-list__direct-search-input {
	border: none;
	background: transparent;
	font-size: 13px;
	color: var(--color-main-text);
	width: 100%;
	padding: 0;
	outline: none;
}

.project-notes-list__direct-search-input::placeholder {
	color: var(--color-text-maxcontrast);
}

.project-notes-list__direct-search-clear {
	border: none;
	background: transparent;
	color: var(--color-text-maxcontrast);
	cursor: pointer;
	font-size: 16px;
	line-height: 1;
	padding: 0 4px;
}

.project-notes-list__direct-search-clear:hover {
	color: var(--color-main-text);
}

.project-notes-list__direct-sidebar-list {
	flex: 1;
	overflow-y: auto;
	padding: 8px;
	display: flex;
	flex-direction: column;
	gap: 4px;
	max-height: 600px;
}

.project-notes-list__direct-sidebar-item {
	display: flex;
	align-items: center;
	gap: 10px;
	padding: 8px 10px;
	border-radius: 10px;
	cursor: pointer;
	background: transparent;
	border: 1px solid transparent;
	transition: background 0.15s ease, border-color 0.15s ease;
}

.project-notes-list__direct-sidebar-item:hover {
	background: var(--color-background-hover);
}

.project-notes-list__direct-sidebar-item--active {
	background: var(--color-primary-element-light);
	border-color: var(--color-primary-element-light);
}

.project-notes-list__direct-sidebar-item--active .project-notes-list__direct-name {
	color: var(--color-primary-element);
	font-weight: 700;
}

.project-notes-list__direct-sidebar-empty {
	padding: 24px 12px;
	text-align: center;
	font-size: 12px;
	color: var(--color-text-maxcontrast);
}

.project-notes-list__direct-avatar {
	width: 36px;
	height: 36px;
	border-radius: 50%;
	background: var(--color-primary-element-light);
	color: var(--color-primary-element);
	display: flex;
	align-items: center;
	justify-content: center;
	font-weight: 700;
	font-size: 14px;
	flex-shrink: 0;
}

.project-notes-list__direct-info {
	display: flex;
	flex-direction: column;
	min-width: 0;
	flex: 1;
}

.project-notes-list__direct-name-row {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 6px;
}

.project-notes-list__direct-name {
	font-weight: 600;
	font-size: 13px;
	color: var(--color-main-text);
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.project-notes-list__direct-chat-badge {
	font-size: 10px;
	font-weight: 700;
	text-transform: uppercase;
	padding: 1px 6px;
	border-radius: 8px;
	background: var(--color-primary-element-light);
	color: var(--color-primary-element);
	letter-spacing: 0.4px;
	flex-shrink: 0;
}

.project-notes-list__direct-meta {
	font-size: 11px;
	color: var(--color-text-maxcontrast);
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.project-notes-list__direct-main {
	flex: 1;
	display: flex;
	flex-direction: column;
	min-width: 0;
	padding: 16px;
}

.project-notes-list__direct-placeholder {
	margin: auto;
	padding: 40px 16px;
}

.project-notes-list__direct-chat-wrapper {
	display: flex;
	flex-direction: column;
	gap: 12px;
	flex: 1;
	min-width: 0;
}

.project-notes-list__direct-active-header {
	display: flex;
	align-items: center;
	justify-content: space-between;
	gap: 12px;
	padding: 10px 14px;
	background: var(--color-background-dark);
	border: 1px solid var(--color-border);
	border-radius: 12px;
}

.project-notes-list__back-btn {
	display: inline-flex;
	align-items: center;
	gap: 4px;
	padding: 6px 10px;
	border: none;
	background: transparent;
	color: var(--color-text-lighter);
	font-size: 12px;
	font-weight: 600;
	cursor: pointer;
	border-radius: 8px;
	transition: background 0.15s ease, color 0.15s ease;
}

.project-notes-list__back-btn:hover {
	background: var(--color-background-hover);
	color: var(--color-main-text);
}

.project-notes-list__back-btn--mobile-only {
	display: none;
}

.project-notes-list__direct-active-user {
	display: flex;
	align-items: center;
	gap: 10px;
	flex: 1;
	min-width: 0;
}

.project-notes-list__direct-active-meta {
	display: flex;
	flex-direction: column;
	min-width: 0;
}

.project-notes-list__direct-active-name {
	font-weight: 700;
	font-size: 13.5px;
	color: var(--color-main-text);
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.project-notes-list__direct-active-sub {
	font-size: 11.5px;
	color: var(--color-text-maxcontrast);
	white-space: nowrap;
	overflow: hidden;
	text-overflow: ellipsis;
}

.project-notes-list__direct-active-actions {
	display: flex;
	align-items: center;
	gap: 8px;
}

.project-notes-list__direct-message-list {
	max-height: 520px;
	overflow-y: auto;
	padding-right: 4px;
}

@media (max-width: 768px) {
	.project-notes-list__direct-layout {
		flex-direction: column;
		border-radius: 12px;
	}

	.project-notes-list__direct-sidebar {
		width: 100%;
		max-width: none;
		border-right: none;
		border-bottom: 1px solid var(--color-border);
	}

	.project-notes-list__direct-sidebar--hidden-mobile {
		display: none;
	}

	.project-notes-list__direct-main--hidden-mobile {
		display: none;
	}

	.project-notes-list__back-btn--mobile-only {
		display: inline-flex;
	}
}

@media (max-width: 1000px) {
	.project-notes-list__header {
		flex-direction: column;
		align-items: stretch;
		gap: 20px;
	}

	.project-notes-list__main-tabs {
		width: 100%;
	}

	.project-notes-list__main-tab {
		flex: 1;
		justify-content: center;
	}

	.project-notes-list__sub-tabs {
		align-self: stretch;
	}

	.project-notes-list__filters {
		align-items: stretch;
		flex-direction: column;
	}

	.project-notes-list__type-filter {
		justify-content: space-between;
	}

	.project-notes-list__sub-tab {
		flex: 1;
		justify-content: center;
	}
}

@media (max-width: 600px) {
	.project-notes-list__grid {
		grid-template-columns: 1fr;
	}
}
</style>
