"""
Stage: Downloading YouTube Video.

Fetches metadata first (to validate duration before spending time on a
download), then pulls the best available audio-only stream. Audio is saved
in whatever container yt-dlp gives us (webm/m4a/opus) — the "Extracting
Audio" stage normalizes it to WAV via ffmpeg, so this stage has no ffmpeg
dependency of its own.
"""

from __future__ import annotations

import json
import secrets
import shutil
import subprocess
from pathlib import Path
from typing import Any, Callable
from urllib.parse import urlsplit

import requests
import yt_dlp

from services.ffmpeg_utils import FfmpegError, probe_duration_seconds
from services.status_writer import StatusWriter


# Tried in order when the default client's metadata fetch or download fails,
# always without cookies. A stale cookie export (Settings -> YouTube Cookies)
# can get the stream rejected on its own, and neither fallback needs one: mweb
# is what yt-dlp's PO Token Guide recommends pairing with a provider
# (Dockerfile), android_vr doesn't need a PO token at all, and android has
# rescued real jobs here once cookies were out of the way (job 58).
FALLBACK_PLAYER_CLIENTS = ("mweb", "android_vr", "android")

# What YouTube refusing the worker looks like, as opposed to a problem with
# the video itself. Customers see the failure message, so these get a plain
# explanation instead of yt-dlp's advice about passing cookies.
_YOUTUBE_BLOCK_MARKERS = ("not a bot", "http error 403", "http error 429")
_YOUTUBE_BLOCK_MESSAGE = (
    "YouTube blocked this download from our servers. Any credit used has been "
    "refunded — please try again, or upload the song file instead."
)

# The blocks that are about the IP address. Another client on the same address
# gets the same answer (job 534), so these move straight to a new address.
_ADDRESS_BLOCK_MARKERS = ("not a bot", "http error 429")

# How many proxy addresses one job may use. Needs "{session}" in the proxy URL.
_MAX_PROXY_ADDRESSES = 4


class DownloadError(Exception):
    pass


class _RedactedStatus:
    """Keeps the proxy's username and password out of the job log. yt-dlp's
    debug output prints its full options, including the proxy URL."""

    def __init__(self, status: StatusWriter, proxies: list[str]) -> None:
        self._status = status
        self._secrets: list[str] = []

        for proxy in proxies:
            credentials = urlsplit(proxy).netloc.rpartition("@")[0]
            self._secrets.append(credentials)

        # After every full "user:password", so those are replaced whole.
        self._secrets += [credentials.partition(":")[2] for credentials in self._secrets]
        self._secrets = [secret for secret in dict.fromkeys(self._secrets) if secret]

    def __getattr__(self, name: str) -> Any:
        return getattr(self._status, name)

    def redact(self, text: str) -> str:
        for secret in self._secrets:
            text = text.replace(secret, "***")

        return text

    def log(self, message: str) -> None:
        self._status.log(self.redact(message))


class _YdlLogger:
    """Routes yt-dlp's own diagnostics into status.log instead of letting
    "quiet"/"no_warnings" swallow them. This matters specifically for the
    PO token provider (Dockerfile/docker-entrypoint.sh): when it isn't
    reachable or isn't producing a valid token, yt-dlp doesn't say so
    directly — it silently drops the formats that needed one and then
    fails with the generic "Requested format is not available", which by
    itself gives no way to tell "PO token problem" apart from any other
    cause. The warning that actually explains *why* formats got dropped
    only surfaces if something is listening for it. Debug lines are
    filtered to plugin/PO-token-related ones — full debug output is
    mostly per-request noise that isn't worth mirroring into the DB via
    StatusWriter.log()."""

    def __init__(self, status: StatusWriter, label: str) -> None:
        self._status = status
        self._label = label

    _DEBUG_KEYWORDS = ("pot", "po token", "plugin", "deno", "node", "runtime", "ejs", "challenge", "js-runtime")

    def debug(self, msg: str) -> None:
        lowered = msg.lower()
        if any(keyword in lowered for keyword in self._DEBUG_KEYWORDS):
            self._status.log(f"[yt-dlp {self._label} debug] {msg}")

    def warning(self, msg: str) -> None:
        self._status.log(f"[yt-dlp {self._label} warning] {msg}")

    def error(self, msg: str) -> None:
        self._status.log(f"[yt-dlp {self._label} error] {msg}")


def _proxy_addresses(proxy: str) -> list[str]:
    """The proxy URLs this job may use, one per IP address: the provider gives
    each session name its own. The names are random so a job that is run again
    doesn't get the address that was just blocked. Without "{session}" there
    is only the one proxy, or none ([""])."""

    if "{session}" not in proxy:
        return [proxy]

    return [proxy.replace("{session}", f"job{secrets.token_hex(5)}") for _ in range(_MAX_PROXY_ADDRESSES)]


def _is_blocked(message: str, markers: tuple[str, ...]) -> bool:
    lowered = message.lower()

    return any(marker in lowered for marker in markers)


def _write_cookie_file(job_dir: Path, cookies_text: str) -> str | None:
    """Optional extra layer on top of the PO token provider (Dockerfile +
    docker-entrypoint.sh) that now handles YouTube's "Sign in to confirm
    you're not a bot" check on its own, cookie-free. Left in as a fallback
    for Settings -> YouTube Cookies (Netscape cookies.txt format) since a
    real logged-in session still works too — just don't rely on it as the
    primary fix: Google rotates session tokens independently of their
    listed expiry, so a static export goes stale within days regardless of
    how carefully it was exported. Written fresh per job rather than
    referencing a shared path since job_dir is an ephemeral per-job
    tempdir on RunPod, not a fixed location."""

    if not cookies_text.strip():
        return None

    cookie_path = job_dir / "cookies.txt"
    cookie_path.write_text(cookies_text, encoding="utf-8")

    return str(cookie_path)


def _log_deno_availability(status: StatusWriter) -> None:
    """Direct, unambiguous check for the JS runtime yt-dlp's signature/n-
    parameter solver ("EJS") needs — not dependent on catching or
    correctly guessing the wording of yt-dlp's own internal debug output,
    which is what actually hid the real problem the first time around
    (see the Dockerfile's Deno install for context)."""

    deno_path = shutil.which("deno")
    status.log(f"[env check] deno on PATH: {deno_path or 'NOT FOUND'}")

    if not deno_path:
        return

    try:
        result = subprocess.run(
            [deno_path, "--version"], capture_output=True, text=True, timeout=10
        )
        status.log(
            f"[env check] deno --version (exit {result.returncode}): "
            f"{result.stdout.strip() or result.stderr.strip()}"
        )
    except Exception as exc:  # noqa: BLE001 - diagnostic only, any failure is worth surfacing
        status.log(f"[env check] deno --version failed to run: {exc}")


def _run_with_fallback_clients(
    opts: dict[str, Any],
    status: _RedactedStatus,
    label: str,
    failure: str,
    action: Callable[[yt_dlp.YoutubeDL], Any],
    addresses: list[str],
) -> Any:
    """Runs `action` with the default client, then with each fallback client,
    then again from the next proxy address if YouTube is blocking this one.
    A block that is about the address skips the remaining clients, except on
    the last address, where they are all that's left to try.

    Blocked addresses are removed from `addresses`, so the first one left is
    the one that worked and the next step carries on from it."""

    while True:
        more_addresses = len(addresses) > 1
        last_exc: Exception | None = None

        for client in (None, *FALLBACK_PLAYER_CLIENTS):
            attempt_opts = dict(opts)

            if addresses[0]:
                attempt_opts["proxy"] = addresses[0]

            if client:
                status.log(f"{failure} ({last_exc}) — retrying via {client} client without cookies…")
                attempt_opts["extractor_args"] = {"youtube": {"player_client": [client]}}
                attempt_opts["logger"] = _YdlLogger(status, f"{label}-{client}-retry")
                attempt_opts.pop("cookiefile", None)

            try:
                with yt_dlp.YoutubeDL(attempt_opts) as ydl:
                    return action(ydl)
            except yt_dlp.utils.DownloadError as exc:
                last_exc = exc

            if more_addresses and _is_blocked(str(last_exc), _ADDRESS_BLOCK_MARKERS):
                break

        details = status.redact(f"{failure}: {last_exc}")
        status.log(details)
        blocked = _is_blocked(details, _YOUTUBE_BLOCK_MARKERS)

        if blocked and more_addresses:
            addresses.pop(0)
            # Stale cookies can cause the block themselves.
            opts = {key: value for key, value in opts.items() if key != "cookiefile"}
            status.log(f"YouTube blocked this proxy address — trying a new one ({len(addresses)} left)")
            continue

        # "from None": the worker logs this traceback, and the original error
        # could carry the proxy's credentials.
        raise DownloadError(_YOUTUBE_BLOCK_MESSAGE if blocked else details) from None


def _song_tags(path: Path, config: dict[str, Any]) -> dict[str, str]:
    """The title/artist tags inside an uploaded file, if it has any — they
    find the lyrics far more reliably than a file name like "track01"."""

    command = [
        config.get("ffprobe_path") or "ffprobe",
        "-v", "error",
        "-show_entries", "format_tags=title,artist",
        "-of", "json",
        str(path),
    ]
    result = subprocess.run(command, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True)

    if result.returncode != 0:
        return {}

    tags = (json.loads(result.stdout or "{}").get("format") or {}).get("tags") or {}

    return {key.lower(): str(value).strip() for key, value in tags.items() if str(value).strip()}


def _use_uploaded_song(config: dict[str, Any], status: StatusWriter) -> dict[str, Any]:
    """The user uploaded the song instead of giving a YouTube link. The PHP
    app saved it in the job folder; on RunPod it's fetched from there first."""

    job_dir = Path(config["job_dir"])
    filename = Path(str(config.get("source_filename") or "")).name
    max_duration = int(config.get("max_video_length_seconds", 600))

    if not filename.startswith("source_audio."):
        raise DownloadError("The uploaded song is missing from the job.")

    song_path = job_dir / filename

    if not song_path.exists():
        callback_base_url = str(config.get("callback_base_url") or "")

        if not callback_base_url:
            raise DownloadError("The uploaded song is missing from the job folder.")

        status.log("Fetching the uploaded song…")
        url = f"{callback_base_url.rstrip('/')}/api/worker/jobs/{config['job_id']}/source"

        with requests.get(url, headers={"X-Worker-Secret": config.get("worker_secret", "")}, stream=True, timeout=60) as response:
            if response.status_code != 200:
                raise DownloadError(f"Could not fetch the uploaded song (HTTP {response.status_code}).")

            with open(song_path, "wb") as handle:
                for chunk in response.iter_content(chunk_size=1024 * 1024):
                    handle.write(chunk)

    status.log(f"Using the uploaded song ({song_path.stat().st_size / 1_048_576:.1f} MB)")

    try:
        duration = int(probe_duration_seconds(str(song_path), config))
    except FfmpegError as exc:
        raise DownloadError("That file couldn't be read as audio. Try MP3, WAV, FLAC, M4A or MP4.") from exc

    if duration <= 0:
        raise DownloadError("Could not find any audio in the uploaded file.")

    if duration > max_duration:
        raise DownloadError(
            f"The song is {duration // 60}m{duration % 60:02d}s long, which exceeds the "
            f"{max_duration // 60}-minute limit."
        )

    tags = _song_tags(song_path, config)
    metadata = {
        "title": tags.get("title") or config.get("source_title") or "Uploaded song",
        "channel": tags.get("artist") or "",
        "thumbnail_url": None,
        "duration_sec": duration,
    }
    status.set_metadata(**metadata)
    status.log(f"Song: \"{metadata['title']}\"{' by ' + metadata['channel'] if metadata['channel'] else ''} ({duration}s)")

    return {"audio_path": str(song_path), **metadata}


def run(config: dict[str, Any], status: StatusWriter) -> dict[str, Any]:
    if config.get("source") == "upload":
        return _use_uploaded_song(config, status)

    url = config["youtube_url"]
    job_dir = Path(config["job_dir"])
    max_duration = int(config.get("max_video_length_seconds", 600))
    cookie_file = _write_cookie_file(job_dir, str(config.get("youtube_cookies", "")))
    # A stream link only works from the IP that requested it, so a job stays
    # on one address unless YouTube blocks it.
    addresses = _proxy_addresses(str(config.get("youtube_proxy") or "").strip())
    address_count = len(addresses)
    status = _RedactedStatus(status, addresses)

    status.log(f"[env check] yt-dlp version: {yt_dlp.version.__version__}")
    _log_deno_availability(status)

    if addresses[0]:
        status.log(f"Using YouTube proxy: {urlsplit(addresses[0]).hostname} (up to {len(addresses)} address(es))")

    status.log(f"Fetching metadata for {url}")

    probe_opts: dict[str, Any] = {
        "quiet": True,
        "verbose": True,
        "noplaylist": True,
        "logger": _YdlLogger(status, "probe"),
        # Deno alone (Dockerfile) only gets a JS runtime on PATH — yt-dlp
        # still needs explicit opt-in to actually download the challenge
        # solver script it runs *in* that runtime ("EJS"), which is off by
        # default. Without this, every non-image format silently
        # disappears with no clearer error than "Requested format is not
        # available", which is what having both a working PO token *and*
        # a working Deno install still wasn't enough to fix.
        # Must be a list, not a bare string — yt-dlp does set(value)
        # internally, and set() on a plain string iterates its individual
        # characters rather than treating it as one item. Confirmed by the
        # exact failure this produced: "Ignoring unsupported remote
        # component(s): s, :, j, g, u, b, e, t, h, i" — literally every
        # character of "ejs:github".
        "remote_components": ["ejs:github"],
    }

    if cookie_file:
        probe_opts["cookiefile"] = cookie_file

    info = _run_with_fallback_clients(
        probe_opts,
        status,
        "probe",
        "Could not fetch video",
        lambda ydl: ydl.extract_info(url, download=False),
        addresses,
    )

    duration = int(info.get("duration") or 0)

    if duration <= 0:
        raise DownloadError("Could not determine the video's duration.")

    if duration > max_duration:
        raise DownloadError(
            f"Video is {duration // 60}m{duration % 60:02d}s long, which exceeds the "
            f"{max_duration // 60}-minute limit configured in Settings."
        )

    metadata = {
        "title": info.get("title"),
        "channel": info.get("uploader") or info.get("channel"),
        "thumbnail_url": info.get("thumbnail"),
        "duration_sec": duration,
    }
    status.set_metadata(**metadata)
    status.log(f"Found \"{metadata['title']}\" ({duration}s) by {metadata['channel']}")

    output_template = str(job_dir / "source_audio.%(ext)s")

    ydl_opts: dict[str, Any] = {
        "format": "bestaudio/best",
        "outtmpl": output_template,
        "noplaylist": True,
        "quiet": True,
        "verbose": True,
        "logger": _YdlLogger(status, "download"),
        # Must be a list, not a bare string — yt-dlp does set(value)
        # internally, and set() on a plain string iterates its individual
        # characters rather than treating it as one item. Confirmed by the
        # exact failure this produced: "Ignoring unsupported remote
        # component(s): s, :, j, g, u, b, e, t, h, i" — literally every
        # character of "ejs:github".
        "remote_components": ["ejs:github"],
    }

    # Not if the metadata only came through after dropping them.
    if cookie_file and len(addresses) == address_count:
        ydl_opts["cookiefile"] = cookie_file

    status.log("Downloading best-quality audio…")

    # The media-CDN step can 403 even though metadata (the probe above) came
    # back fine, since that's a lighter-weight, less-gated request.
    _run_with_fallback_clients(
        ydl_opts, status, "download", "Download failed", lambda ydl: ydl.download([url]), addresses
    )

    candidates = sorted(job_dir.glob("source_audio.*"))

    if not candidates:
        raise DownloadError("Download finished but no audio file was found on disk.")

    audio_path = candidates[0]
    status.log(f"Audio saved to {audio_path.name}")

    return {"audio_path": str(audio_path), **metadata}
