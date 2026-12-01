<section class="hero-section">
  <div class="container">
    <div class="row align-items-center g-5">
      <div class="col-lg-7">
        <span class="badge rounded-pill badge-tint mb-3 px-3 py-2">
          <i class="bi bi-stars text-gradient me-1"></i> The Smarter Way to Make Karaoke Online
        </span>
        <h1 class="hero-title mb-3">Turn your songs<br>into karaoke videos.</h1>
        <p class="hero-subtitle mb-4">
          Upload a song. We separate the vocals, sync the lyrics word-by-word, add a video
          background, and render a studio-quality karaoke MP4 &mdash; no editing required.
        </p>

        <div class="glass-card p-4 p-md-5" id="generateCard">
          <form id="generateForm" novalidate>
            <div class="source-switch mb-3" role="tablist" aria-label="Where the song comes from">
              <button type="button" class="source-switch-btn active" data-source="upload" role="tab" aria-selected="true" aria-controls="uploadPanel">
                <i class="bi bi-upload me-1"></i>Upload a file
              </button>
              <button type="button" class="source-switch-btn" data-source="youtube" role="tab" aria-selected="false" aria-controls="youtubePanel">
                <i class="bi bi-youtube me-1"></i>YouTube link
              </button>
            </div>

            <div id="youtubePanel" class="d-none" role="tabpanel">
              <label for="youtubeUrl" class="form-label fw-semibold">YouTube video URL</label>
              <div class="input-group input-group-lg mb-2">
                <span class="input-group-text bg-transparent border-0 ps-0"><i class="bi bi-youtube text-danger fs-4"></i></span>
                <input
                  type="url"
                  class="form-control form-control-ak"
                  id="youtubeUrl"
                  name="youtube_url"
                  placeholder="https://www.youtube.com/watch?v=..."
                  autocomplete="off"
                >
              </div>
              <div class="form-text mb-2">Only link videos you own or have permission to use.</div>
            </div>

            <div id="uploadPanel" class="mb-2" role="tabpanel">
              <label class="drop-zone" id="dropZone" for="songFile">
                <input type="file" class="visually-hidden" id="songFile" name="song_file"
                       accept="audio/*,video/*,.mp3,.wav,.flac,.m4a,.aac,.ogg,.oga,.opus,.wma,.aif,.aiff,.amr,.mp4,.m4v,.mov,.mkv,.webm,.avi,.wmv,.flv,.3gp,.mpeg,.mpg">
                <span class="drop-zone-empty" id="dropZoneEmpty">
                  <i class="bi bi-music-note-beamed fs-2 text-gradient d-block mb-2"></i>
                  <span class="fw-semibold d-block">Drop a song here, or choose a file</span>
                  <span class="text-secondary small d-block mb-3">
                    MP3, WAV, FLAC, M4A, MP4 and most other audio or video files, up to 200 MB.
                  </span>
                  <span class="btn btn-outline-secondary btn-sm">Choose a file</span>
                </span>
                <span class="drop-zone-file d-none" id="dropZoneFile">
                  <i class="bi bi-file-earmark-music fs-3 text-gradient"></i>
                  <span class="flex-grow-1 text-start overflow-hidden">
                    <span class="fw-semibold d-block text-truncate" id="songFileName"></span>
                    <span class="text-secondary small" id="songFileSize"></span>
                  </span>
                  <button type="button" class="btn btn-sm btn-outline-secondary" id="songFileRemove" aria-label="Remove this file">
                    <i class="bi bi-x-lg"></i>
                  </button>
                </span>
              </label>
              <div class="form-text">Only upload songs you have the right to use.</div>
            </div>

            <div class="invalid-feedback d-block text-danger small mb-3" id="urlError" style="display:none !important;"></div>

            <div class="mb-4">
              <label for="language" class="form-label fw-semibold">Song language</label>
              <select class="form-control form-control-ak" id="language" name="language">
                <option value="auto">Auto-detect</option>
                <option value="ta">Tamil</option>
                <option value="ml">Malayalam</option>
                <option value="hi">Hindi</option>
                <option value="en">English</option>
              </select>
              <div class="form-text">If you know the song's language, picking it directly is more reliable than auto-detect.</div>
            </div>

            <div class="mb-4">
              <div class="form-check form-switch">
                <input class="form-check-input" type="checkbox" id="useLyrics" aria-controls="lyricsPanel" aria-expanded="false">
                <label class="form-check-label fw-semibold" for="useLyrics">
                  Paste lyrics (optional) &mdash; more accurate for Indian languages
                </label>
              </div>
              <div class="form-text">Leave this off and we'll find the lyrics for you.</div>

              <div class="mt-3 d-none" id="lyricsPanel">
                <div class="d-flex justify-content-between align-items-center gap-2 mb-2">
                  <label for="lyrics" class="form-label fw-semibold mb-0">Lyrics</label>
                  <label for="lyricsFile" class="btn btn-sm btn-outline-secondary mb-0">
                    <i class="bi bi-upload me-1"></i>Upload .txt or .lrc
                  </label>
                  <input type="file" class="d-none" id="lyricsFile" accept=".txt,.lrc,text/plain">
                </div>
                <textarea
                  class="form-control form-control-ak"
                  id="lyrics"
                  name="lyrics"
                  rows="8"
                  maxlength="10000"
                  spellcheck="false"
                  placeholder="First line of the song&#10;Second line&#10;&#10;Next verse..."
                ></textarea>
                <div class="d-flex justify-content-between gap-3 form-text">
                  <span>
                    One line per lyric line, with repeated lines written out each time. Tamil, Malayalam or Hindi
                    script, or English letters, all work. An .lrc file with timestamps gives the most accurate timing.
                  </span>
                  <span class="text-nowrap" id="lyricsCount">0 / 10,000</span>
                </div>
                <div class="text-danger small mt-1" id="lyricsError" style="display:none;"></div>
              </div>
            </div>

            <div class="form-check form-switch mb-4">
              <input class="form-check-input" type="checkbox" id="keepVocals" name="keep_vocals">
              <label class="form-check-label text-secondary" for="keepVocals">
                Keep original vocals (lyric-video mode instead of karaoke)
              </label>
            </div>

            <button type="submit" class="gradient-btn btn btn-lg w-100" id="generateBtn">
              <i class="bi bi-magic me-2"></i>Generate Karaoke
            </button>
            <p class="text-secondary small text-center mt-3 mb-0">
              Max song length: <?= (int) ($maxDurationSeconds / 60) ?> minutes. We only use the audio track.
            </p>
          </form>
        </div>
      </div>

      <div class="col-lg-5">
        <div class="glass-card p-4">
          <h6 class="text-uppercase text-secondary small fw-bold mb-4">How it works</h6>
          <div class="d-flex flex-column gap-3">
            <div class="d-flex align-items-start gap-3">
              <span class="step-icon"><i class="bi bi-upload"></i></span>
              <div>
                <div class="fw-semibold">1. Upload your song</div>
                <div class="text-secondary small">An audio or video file you have the right to use.</div>
              </div>
            </div>
            <div class="d-flex align-items-start gap-3">
              <span class="step-icon"><i class="bi bi-soundwave"></i></span>
              <div>
                <div class="fw-semibold">2. AI does the work</div>
                <div class="text-secondary small">Vocal removal, lyric sync, and video background &mdash; automatically.</div>
              </div>
            </div>
            <div class="d-flex align-items-start gap-3">
              <span class="step-icon"><i class="bi bi-image"></i></span>
              <div>
                <div class="fw-semibold">3. Background added</div>
                <div class="text-secondary small">A background image is picked for you automatically.</div>
              </div>
            </div>
            <div class="d-flex align-items-start gap-3">
              <span class="step-icon"><i class="bi bi-download"></i></span>
              <div>
                <div class="fw-semibold">4. Preview &amp; download</div>
                <div class="text-secondary small">Get a ready-to-sing 1080p MP4.</div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</section>

<?= partial('partials/supporting-pages') ?>
