package md.film.tv.ui.player

import androidx.lifecycle.ViewModel
import androidx.lifecycle.viewModelScope
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.launch
import kotlinx.coroutines.delay
import md.film.tv.data.FilmotecaRepository
import md.film.tv.data.PlaybackResult
import md.film.tv.data.remote.dto.PlaybackResponse
import md.film.tv.data.remote.dto.WatchProgressRequest

sealed interface PlayerUiState {
    data object Loading : PlayerUiState
    data class Ready(val data: PlaybackResponse) : PlayerUiState
    /** Logged in but no active entitlement — show the "buy on phone/PC" screen. */
    data object NoAccess : PlayerUiState
    data object NeedsReauth : PlayerUiState
    data class Error(val message: String) : PlayerUiState
}

class PlayerViewModel(private val repository: FilmotecaRepository) : ViewModel() {

    private val _state = MutableStateFlow<PlayerUiState>(PlayerUiState.Loading)
    val state: StateFlow<PlayerUiState> = _state.asStateFlow()

    private var slug: String? = null
    private var episodeId: String? = null
    private var watchedSeconds = 0
    private var lastReportAt = android.os.SystemClock.elapsedRealtime()
    private var wasPlaying = false
    private var verifiedAt = android.os.SystemClock.elapsedRealtime()

    init {
        viewModelScope.launch {
            while (true) {
                delay(5000)
                if (wasPlaying && android.os.SystemClock.elapsedRealtime() - verifiedAt >= 85000) {
                    wasPlaying = false
                    _state.value = PlayerUiState.Error("Conexiunea pentru verificarea accesului s-a întrerupt. Încearcă din nou.")
                }
            }
        }
    }

    fun load(slug: String, episodeId: String? = null) {
        this.slug = slug
        this.episodeId = episodeId
        _state.value = PlayerUiState.Loading
        watchedSeconds = 0
        wasPlaying = false
        lastReportAt = android.os.SystemClock.elapsedRealtime()
        viewModelScope.launch {
            _state.value = when (val result = repository.playback(slug, episodeId)) {
                is PlaybackResult.Ready -> PlayerUiState.Ready(result.data)
                PlaybackResult.NoAccess -> PlayerUiState.NoAccess
                PlaybackResult.Unauthorized -> PlayerUiState.NeedsReauth
                is PlaybackResult.Error -> PlayerUiState.Error(result.message)
            }
        }
    }

    /** Used by the "Verifică din nou" button after the user pays on another device. */
    fun refresh() {
        slug?.let { load(it, episodeId) }
    }

    /**
     * Report playback progress so the server's continue-watching rail and view
     * counts stay in sync with what's watched on the TV. Best-effort.
     */
    fun reportProgress(positionSeconds: Int, durationSeconds: Int, eventType: String) {
        val data = (state.value as? PlayerUiState.Ready)?.data ?: return
        val contentId = data.content?.id ?: return
        val sessionToken = data.playback.sessionToken ?: return

        val now = android.os.SystemClock.elapsedRealtime()
        if (wasPlaying) watchedSeconds += ((now - lastReportAt) / 1000).toInt().coerceIn(0, 120)
        lastReportAt = now
        if (!wasPlaying && eventType == "play") verifiedAt = now
        wasPlaying = eventType == "play" || eventType == "heartbeat"
        val totalWatched = watchedSeconds
        viewModelScope.launch {
            val status = repository.reportProgress(
                WatchProgressRequest(
                    sessionToken = sessionToken,
                    contentId = contentId,
                    contentFormatId = data.playback.contentFormatId,
                    episodeId = episodeId ?: data.episode?.id,
                    positionSeconds = positionSeconds,
                    durationSeconds = durationSeconds,
                    watchTimeSeconds = totalWatched,
                    eventType = eventType,
                ),
            )
            if (status != null && status in 200..299) verifiedAt = android.os.SystemClock.elapsedRealtime()
            if (status in listOf(401, 403, 404, 409)) {
                wasPlaying = false
                _state.value = PlayerUiState.Error(if (status == 409) "Contul redă deja un film pe alt dispozitiv. Oprește acea redare și încearcă din nou." else "Accesul la acest film a expirat sau a fost oprit.")
            }
        }
    }
}
