/**
 * ShowPilot FPP MultiSync Plugin
 * 
 * Hooks into FPP's MultiSync system to receive precise playback position
 * callbacks directly from FPP's internal engine. Writes sync events to
 * a named FIFO pipe at /tmp/SHOWPILOT_FIFO which the Node daemon reads.
 * 
 * This gives the daemon sub-millisecond accurate position data compared
 * to polling /api/fppd/status over HTTP every 250ms.
 * 
 * Events written (one per line):
 *   MediaSyncStart/filename
 *   MediaSyncStop/filename  
 *   MediaSyncPacket/filename/seconds
 *   MediaOpen/filename
 *
 * Cooldown enforcement (v0.14.0+):
 *
 * Also hooks FPP's "query_next" playlist callback, which FPP calls
 * synchronously the moment a playlist item finishes, before it advances.
 * If the next item in the running (top-level) playlist is a sequence that
 * ShowPilot has put in cooldown, we ask FPP to continue the same playlist
 * at the first item after it that is NOT in cooldown.
 *
 * This replaces the pre-0.14 approach of rewriting the operator's playlist
 * JSON on disk (removing the cooled entry, re-inserting it later). Nothing
 * the operator owns is ever modified: if this plugin is disabled, crashes,
 * or is uninstalled, FPP simply plays the playlist as written.
 *
 * The cooldown list is written by showpilot_listener.php to
 * <media>/config/showpilot-cooldown-active.json:
 *   { "cooldowns": { "SequenceName": <until epoch seconds>, ... },
 *     "exclude":   [ "<request pool playlist>", "ShowPilot Queue" ] }
 *
 * Why the jump runs on a worker thread instead of inside the callback:
 * the callback runs on fppd's playlist thread while it holds the playlist
 * mutex mid-transition. FPP 10 defers a re-entrant Play() safely, but
 * FPP 8.x/9.x would run it inline and clobber the transition's state.
 * A separate thread blocks on that same mutex until the transition has
 * fully completed, then performs FPP's own "jump to index in the already
 * running playlist" path (Playlist::Play with same file + same repeat +
 * position >= 0) — no reload, shuffle order and schedule entry preserved.
 * Same code path on every supported FPP version. The trade-off is that
 * FPP has already started the cooled item when the jump lands, so it is
 * cut after a few milliseconds rather than never starting at all.
 *
 * Requests across a schedule changeover:
 *
 * When the schedule stops a playlist gracefully (its end time, or a higher
 * schedule row taking over) while a viewer request is playing, FPP lets the
 * request finish, then hands back to the playlist the request interrupted:
 * it resumes that playlist's paused item and plays it to the end before the
 * next playlist can start. A request that was already lined up after the
 * playing one is dropped. So a schedule item (often a long "static" filler)
 * played on after the changeover, between and after the requests.
 *
 * Two parts here, both on FPP's playlist thread, driven by
 * <media>/config/showpilot-request-pending.json, which the listener writes:
 *   { "requestPlaylists": [ "<request pool playlist>", "ShowPilot Queue" ],
 *     "interruptedPlaylist": "<name>",   // schedule playlist a request paused, or ""
 *     "pending": { "playlist": "...", "position": <1-based>, "name": "...",
 *                  "since": <epoch secs> } }   // or null
 *  1. query_next of an inserted request playlist while FPP is stopping
 *     gracefully: the request has just finished. Remember the request that
 *     was lined up after it (FPP is about to drop it), and if the request had
 *     paused a schedule item, stop the stack instead of letting that item
 *     resume. (Player::GetPlaylistName() is the inserted playlist here, not
 *     the schedule's; spIsNested() tells the two apart.) FPP defers a
 *     stop called from here until the transition has unwound, which is just
 *     after its hand-back; the paused item is
 *     re-opened and closed again within the same playlist tick. The player
 *     is then idle and the scheduler starts the next playlist.
 *     The same when a schedule playlist itself finishes an item while it
 *     stops gracefully (Interrupt Schedule off): FPP drops the request
 *     queued after that item, so remember it.
 *  2. query_next at the end of the next top-level playlist's lead-in: insert
 *     the remembered request there, so it plays before that playlist's first
 *     song (InsertPlaylistAsNext from query_next is the use FPP documents for
 *     this hook). Requests after it chain on as usual.
 * A playlist with a lead-out is left to FPP, which plays it as written.
 *
 * Update notice (v0.14.22+):
 *
 * When the ShowPilot server says a newer plugin is out, the listener writes
 * <media>/config/showpilot-update.json: { "message": "..." }. A small thread
 * here checks that file once a minute and shows the message as an FPP
 * warning (the banner at the top of every FPP page) with a button to the
 * Plugin Manager; when the file is gone the warning is removed.
 */

#include "fpp-pch.h"

#include <sys/stat.h>
#include <fcntl.h>
#include <pwd.h>
#include <unistd.h>
#include <atomic>
#include <cerrno>
#include <string>
#include <cstring>
#include <mutex>

#include <condition_variable>
#include <ctime>
#include <set>
#include <thread>
#include <chrono>

#include "Plugin.h"
#include "MultiSync.h"
#include "Player.h"
#include "Warnings.h"
#include "fppversion.h"

#define SHOWPILOT_FIFO_PATH "/tmp/SHOWPILOT_FIFO"
#define SHOWPILOT_COOLDOWN_FILE "/showpilot-cooldown-active.json"
#define SHOWPILOT_UPDATE_FILE "/showpilot-update.json"
#define SHOWPILOT_PENDING_FILE "/showpilot-request-pending.json"
#define SHOWPILOT_CHANGEOVER_FILE "/showpilot-changeover.json"
// How long a request remembered at a changeover waits for the next playlist
// to reach the end of its lead-in.
#define SHOWPILOT_CARRY_SECONDS 60
// A pending request older than this is stale (the listener stopped updating).
#define SHOWPILOT_PENDING_MAX_AGE 900

// FPP_DIR_CONFIG resolves the real media dir on every current image; keep a
// literal fallback so the plugin still builds against any tree lacking it.
static std::string ShowPilotCooldownPath() {
#ifdef FPP_DIR_CONFIG
    return FPP_DIR_CONFIG(SHOWPILOT_COOLDOWN_FILE);
#else
    return std::string("/home/fpp/media/config") + SHOWPILOT_COOLDOWN_FILE;
#endif
}

static std::string ShowPilotUpdatePath() {
#ifdef FPP_DIR_CONFIG
    return FPP_DIR_CONFIG(SHOWPILOT_UPDATE_FILE);
#else
    return std::string("/home/fpp/media/config") + SHOWPILOT_UPDATE_FILE;
#endif
}

static std::string ShowPilotPendingPath() {
#ifdef FPP_DIR_CONFIG
    return FPP_DIR_CONFIG(SHOWPILOT_PENDING_FILE);
#else
    return std::string("/home/fpp/media/config") + SHOWPILOT_PENDING_FILE;
#endif
}

static std::string ShowPilotChangeoverPath() {
#ifdef FPP_DIR_CONFIG
    return FPP_DIR_CONFIG(SHOWPILOT_CHANGEOVER_FILE);
#else
    return std::string("/home/fpp/media/config") + SHOWPILOT_CHANGEOVER_FILE;
#endif
}

static std::string ShowPilotPlaylistPath(const std::string &name) {
#ifdef FPP_DIR_PLAYLIST
    return FPP_DIR_PLAYLIST("/" + name + ".json");
#else
    return std::string("/home/fpp/media/playlists/") + name + ".json";
#endif
}

// True when the player's current playlist was inserted into another one (a
// request playing over a schedule playlist). FPP 10.3 added
// Playlist::GetLevelCount(); this overload is picked at compile time when it
// exists. On 10.0-10.2 the second one is used instead: GetCurrentStatus(),
// public since 10.0, adds "breadcrumbs" only when the playlist has a parent.
// It takes the playlist's recursive mutex, so calling it from query_next on
// the playlist thread is safe.
template <typename P>
static auto spIsNested(P &pl, int) -> decltype(pl.GetLevelCount(), bool())
{
    return pl.GetLevelCount() > 1;
}
template <typename P>
static bool spIsNested(P &pl, long)
{
    Json::Value st;
    pl.GetCurrentStatus(st);
    return st.isMember("breadcrumbs") && st["breadcrumbs"].isArray() && st["breadcrumbs"].size() > 0;
}

class ShowPilotPlugin : public FPPPlugin, public MultiSyncPlugin
{
public:
    ShowPilotPlugin()
        : FPPPlugin("fpp-showpilot-sync"),
          m_stopWorker(false),
          m_hasJob(false)
    {
        LogInfo(VB_PLUGIN, "ShowPilot: Initializing MultiSync plugin\n");
        MultiSync::INSTANCE.addMultiSyncPlugin(this);
        {
            std::lock_guard<std::mutex> lock(m_mutex);
            openFifoLocked();
        }
        m_worker = std::thread(&ShowPilotPlugin::cooldownWorker, this);
        LogInfo(VB_PLUGIN, "ShowPilot: cooldown playlist hook active\n");
        m_updateWorker = std::thread(&ShowPilotPlugin::updateNoticeWorker, this);
    }

    virtual ~ShowPilotPlugin()
    {
        {
            std::lock_guard<std::mutex> lk(m_jobMutex);
            m_stopWorker = true;
        }
        m_jobCv.notify_all();
        {
            std::lock_guard<std::mutex> lk(m_updateMutex);
            m_stopUpdate = true;
        }
        m_updateCv.notify_all();
        if (m_worker.joinable()) m_worker.join();
        if (m_updateWorker.joinable()) m_updateWorker.join();
        setUpdateWarning("");
        MultiSync::INSTANCE.removeMultiSyncPlugin(this);
        std::lock_guard<std::mutex> lock(m_mutex);
        if (m_fd >= 0) { close(m_fd); m_fd = -1; }
    }

    // ---- Cooldown: FPP playlist decision hook -------------------------
    virtual void playlistCallback(const Json::Value &playlist, const std::string &action,
                                  const std::string &section, int item) override
    {
        if (action != "query_next") return;
        try {
            // True when it inserted a request: the cooldown check runs when
            // FPP comes back to this item after the request.
            if (handleChangeover(playlist, section, item)) return;
        } catch (...) {
            LogWarn(VB_PLUGIN, "ShowPilot: changeover hook error (ignored)\n");
        }
        try {
            handleQueryNext(playlist, section, item);
        } catch (...) {
            // Never let a cooldown problem take down fppd's playlist thread.
            LogWarn(VB_PLUGIN, "ShowPilot: cooldown hook error (ignored)\n");
        }
    }

    virtual void SendMediaOpenPacket(const std::string &filename) override
    {
        write("MediaOpen/" + filename + "\n");
    }

    virtual void SendMediaSyncStartPacket(const std::string &filename) override
    {
        m_lastMediaHalfSecond = -1;
        write("MediaSyncStart/" + filename + "\n");
        LogInfo(VB_PLUGIN, "ShowPilot: MediaSyncStart: %s\n", filename.c_str());
    }

    virtual void SendMediaSyncStopPacket(const std::string &filename) override
    {
        m_lastMediaHalfSecond = -1;
        write("MediaSyncStop/" + filename + "\n");
        LogInfo(VB_PLUGIN, "ShowPilot: MediaSyncStop: %s\n", filename.c_str());
    }

    virtual void SendMediaSyncPacket(const std::string &filename, float seconds) override
    {
        // Only send when half-second boundary changes — ~2 updates/sec is enough
        int curTS = static_cast<int>(seconds * 2.0f);
        if (m_lastMediaHalfSecond.exchange(curTS) == curTS) return;
        char buf[32];
        snprintf(buf, sizeof(buf), "%.6f", (double)seconds);
        write("MediaSyncPacket/" + filename + "/" + std::string(buf) + "\n");
    }

private:
    int m_fd = -1;                             // guarded by m_mutex
    std::atomic<int> m_lastMediaHalfSecond{-1};
    std::mutex m_mutex;
    bool m_warnedNotFifo = false;              // guarded by m_mutex

    struct JumpJob {
        std::string playlist;
        int repeat = 0;
        int expectedPos = 0;   // 1-based global position of the cooled item (Player::GetPosition())
        int targetPos = 0;     // 0-based global position to continue at (Playlist::Play position)
        std::string cooledName;
        std::string targetName;
    };
    // ---- Update notice (v0.14.22+) -------------------------------------
    std::thread m_updateWorker;
    std::mutex m_updateMutex;
    std::condition_variable m_updateCv;
    bool m_stopUpdate = false;
    std::string m_updateShown;   // message currently shown in FPP, "" for none

    // Plain text only: FPP puts warning text into the page as HTML.
    static std::string plainText(const std::string &in)
    {
        std::string out;
        for (char c : in) {
            if (c == '<' || c == '>' || c == '&' || c == '"' || c == '\'' || (unsigned char)c < 0x20) continue;
            out += c;
            if (out.size() >= 300) break;
        }
        return out;
    }

    static std::string readUpdateMessage()
    {
        std::string path = ShowPilotUpdatePath();
        if (access(path.c_str(), R_OK) != 0) return "";
        Json::Value root;
        if (!LoadJsonFromFile(path, root) || !root.isObject()) return "";
        const Json::Value &m = root["message"];
        return m.isString() ? plainText(m.asString()) : "";
    }

    void setUpdateWarning(const std::string &msg)
    {
        if (msg == m_updateShown) return;
        if (!m_updateShown.empty()) WarningHolder::RemoveWarning(0, m_updateShown);
        m_updateShown = msg;
        if (!msg.empty()) {
            WarningHolder::AddWarning(0, msg, "plugins.php", "Plugin Manager");
            LogInfo(VB_PLUGIN, "ShowPilot: update notice shown: %s\n", msg.c_str());
        }
    }

    void updateNoticeWorker()
    {
        while (true) {
            try {
                setUpdateWarning(readUpdateMessage());
            } catch (...) {
                LogWarn(VB_PLUGIN, "ShowPilot: update notice error (ignored)\n");
            }
            std::unique_lock<std::mutex> lk(m_updateMutex);
            if (m_updateCv.wait_for(lk, std::chrono::seconds(60), [this] { return m_stopUpdate; })) return;
        }
    }

    std::thread m_worker;
    std::mutex m_jobMutex;
    std::condition_variable m_jobCv;
    std::atomic<bool> m_stopWorker;
    bool m_hasJob;
    JumpJob m_job;

    // Entry name as ShowPilot knows it: file name without directory or extension.
    static std::string entryName(const Json::Value &e)
    {
        std::string type = e.get("type", "").asString();
        std::string f;
        if (type == "sequence" || type == "both") f = e.get("sequenceName", "").asString();
        else if (type == "media") f = e.get("mediaName", "").asString();
        else return "";
        size_t slash = f.find_last_of('/');
        if (slash != std::string::npos) f = f.substr(slash + 1);
        size_t dot = f.find_last_of('.');
        if (dot != std::string::npos && dot > 0) f = f.substr(0, dot);
        // "Song .fseq" is "Song" in ShowPilot (sp_song_name in the listener).
        size_t a = f.find_first_not_of(" \t\r\n");
        if (a == std::string::npos) return "";
        return f.substr(a, f.find_last_not_of(" \t\r\n") - a + 1);
    }

    // Loads active (unexpired) cooldowns. Returns false if nothing to enforce
    // for this playlist.
    static bool loadCooldowns(const std::string &playlistName, std::set<std::string> &out)
    {
        std::string path = ShowPilotCooldownPath();
        if (access(path.c_str(), R_OK) != 0) return false;
        Json::Value root;
        if (!LoadJsonFromFile(path, root) || !root.isObject()) return false;

        const Json::Value &ex = root["exclude"];
        if (ex.isArray()) {
            for (const auto &x : ex) {
                if (x.isString() && x.asString() == playlistName) return false;
            }
        }
        const Json::Value &cd = root["cooldowns"];
        if (!cd.isObject()) return false;
        time_t now = time(nullptr);
        for (const auto &name : cd.getMemberNames()) {
            const Json::Value &v = cd[name];
            if (v.isNumeric() && (time_t)v.asInt64() > now) out.insert(name);
        }
        return !out.empty();
    }

    // ---- Requests across a schedule changeover ---------------------------
    struct PendingInfo {
        std::set<std::string> requestPlaylists;
        std::string interruptedPlaylist;   // schedule playlist a request paused, "" for none
        bool hasPending = false;
        std::string playlist;
        int position = 0;      // 1-based, as FPP's Insert Playlist commands take it
        std::string name;
    };

    // A request remembered when a request finished at a changeover, to be
    // played at the end of the next playlist's lead-in. Guarded by m_carryMutex.
    struct Carry {
        std::string playlist;
        int position = -1;     // 0-based, as Player::InsertPlaylistAsNext takes it
        std::string name;
        time_t until = 0;
    };
    std::mutex m_carryMutex;
    Carry m_carry;

    // FPP 10.0+ defers a stop or start called from inside a playlist
    // callback until the transition has unwound; 9.x ran it inline, in the
    // middle of the transition.
    static bool fppDefersReentrantCalls()
    {
        static const int major = atoi(getFPPMajorVersion());
        return major >= 10;
    }

    static bool loadPending(PendingInfo &out)
    {
        std::string path = ShowPilotPendingPath();
        if (access(path.c_str(), R_OK) != 0) return false;
        Json::Value root;
        if (!LoadJsonFromFile(path, root) || !root.isObject()) return false;
        const Json::Value &rp = root["requestPlaylists"];
        if (rp.isArray()) {
            for (const auto &x : rp) {
                if (x.isString() && !x.asString().empty()) out.requestPlaylists.insert(x.asString());
            }
        }
        if (out.requestPlaylists.empty()) return false;
        if (root["interruptedPlaylist"].isString()) out.interruptedPlaylist = root["interruptedPlaylist"].asString();
        const Json::Value &p = root["pending"];
        if (p.isObject() && p["playlist"].isString() && p["name"].isString() &&
            p["position"].isNumeric() && p["since"].isNumeric()) {
            out.playlist = p["playlist"].asString();
            out.position = p["position"].asInt();
            out.name = p["name"].asString();
            time_t since = (time_t)p["since"].asInt64();
            time_t now = time(nullptr);
            out.hasPending = !out.name.empty() && out.position > 0 &&
                             out.requestPlaylists.count(out.playlist) &&
                             since <= now + 60 && now - since <= SHOWPILOT_PENDING_MAX_AGE;
        }
        return true;
    }

    // Tells the listener which playlist a remembered request now plays in
    // front of, so ShowPilot's "Up Next" names that playlist's first song
    // instead of the old playlist's. The listener stops using it once that
    // playlist plays a song of its own.
    static void writeChangeoverNote(const std::string &playlistName)
    {
        Json::Value root;
        root["playlist"] = playlistName;
        root["at"] = (Json::Int64)time(nullptr);
        Json::StreamWriterBuilder wb;
        wb["indentation"] = "";
        std::string json = Json::writeString(wb, root);
        std::string path = ShowPilotChangeoverPath();
        std::string tmp = path + ".tmp";
        FILE *f = fopen(tmp.c_str(), "w");
        if (!f) {
            LogWarn(VB_PLUGIN, "ShowPilot: could not write %s: %s\n", tmp.c_str(), strerror(errno));
            return;
        }
        bool ok = fwrite(json.data(), 1, json.size(), f) == json.size();
        ok = (fclose(f) == 0) && ok;
        if (ok) {
            chmod(tmp.c_str(), 0644);
            // The listener runs as fpp and removes the note when it's done.
            if (struct passwd *pw = getpwnam("fpp")) {
                if (chown(tmp.c_str(), pw->pw_uid, pw->pw_gid) != 0) { /* readable either way */ }
            }
        }
        if (!ok || rename(tmp.c_str(), path.c_str()) != 0) {
            unlink(tmp.c_str());
            LogWarn(VB_PLUGIN, "ShowPilot: could not update %s\n", path.c_str());
        }
    }

    // Lead-out items of a playlist on disk; -1 when it can't be read.
    static int leadOutCount(const std::string &playlistName)
    {
        if (playlistName.empty() || playlistName.find('/') != std::string::npos) return -1;
        Json::Value root;
        if (!LoadJsonFromFile(ShowPilotPlaylistPath(playlistName), root) || !root.isObject()) return -1;
        const Json::Value &lo = root["leadOut"];
        return lo.isArray() ? (int)lo.size() : 0;
    }

    // Returns true when it inserted a remembered request.
    bool handleChangeover(const Json::Value &playlist, const std::string &section, int item)
    {
        if (!fppDefersReentrantCalls()) return false;
        std::string name = playlist.get("name", "").asString();
        if (name.empty()) return false;
        std::shared_ptr<Playlist> cur = Player::INSTANCE.PlaylistSnapshot();
        if (!cur || cur->GetPlaylistName() != name) return false;
        bool nested = spIsNested(*cur, 0);

        if (nested) {
            // An inserted playlist finished an item. While FPP is stopping
            // gracefully it ends that playlist now (after a lead-in or main
            // item) and hands back to the playlist below it.
            if (section != "LeadIn" && section != "MainPlaylist") return false;
            if (Player::INSTANCE.GetStatus() != FPP_STATUS_STOPPING_GRACEFULLY) return false;
            PendingInfo info;
            if (!loadPending(info) || !info.requestPlaylists.count(name)) return false;
            Json::Value cfg = Player::INSTANCE.GetConfig();
            if (cfg.get("name", "").asString() != name) return false;
            if (cfg["leadOut"].isArray() && !cfg["leadOut"].empty()) return false;   // FPP plays it next

            std::string ended = entryName(playlist["currentEntry"]);
            {
                std::lock_guard<std::mutex> lk(m_carryMutex);
                m_carry = Carry();
                if (info.hasPending && info.name != ended) {
                    m_carry.playlist = info.playlist;
                    m_carry.position = info.position - 1;
                    m_carry.name = info.name;
                    m_carry.until = time(nullptr) + SHOWPILOT_CARRY_SECONDS;
                }
            }
            if (info.hasPending && info.name != ended) {
                LogInfo(VB_PLUGIN, "ShowPilot: request '%s' finished as the schedule changes over; '%s' plays first in the next playlist\n",
                        ended.c_str(), info.name.c_str());
            }
            const std::string &top = info.interruptedPlaylist;
            if (top.empty()) return false;   // no schedule item paused under the request

            int leadOut = leadOutCount(top);
            if (leadOut != 0) {
                LogInfo(VB_PLUGIN, "ShowPilot: '%s' has a lead-out (or can't be read); FPP finishes it as written\n",
                        top.c_str());
                return false;
            }
            // FPP defers this until the request playlist has gone idle and
            // handed back, then stops the playlist it handed back to.
            Player::INSTANCE.StopNow(Player::INSTANCE.GetForceStopped() ? 1 : 0);
            LogInfo(VB_PLUGIN, "ShowPilot: request '%s' finished while '%s' stops gracefully; ending '%s' instead of resuming the item the request interrupted\n",
                    ended.c_str(), top.c_str(), top.c_str());
            return false;
        }

        // Top-level schedule playlist finishing an item while it stops
        // gracefully: FPP ends it now and drops a request queued after the
        // item (Interrupt Schedule off). Remember that request too.
        if (Player::INSTANCE.GetStatus() == FPP_STATUS_STOPPING_GRACEFULLY) {
            if (section != "LeadIn" && section != "MainPlaylist") return false;
            PendingInfo info;
            if (!loadPending(info) || info.requestPlaylists.count(name) || !info.hasPending) return false;
            Json::Value cfg = Player::INSTANCE.GetConfig();
            if (cfg.get("name", "").asString() != name) return false;
            if (cfg["leadOut"].isArray() && !cfg["leadOut"].empty()) return false;   // FPP plays it next
            {
                std::lock_guard<std::mutex> lk(m_carryMutex);
                // Already remembered when the request before it ended (FPP
                // then hands back to this playlist's finished item).
                if (m_carry.name == info.name && time(nullptr) <= m_carry.until) return false;
                m_carry.playlist = info.playlist;
                m_carry.position = info.position - 1;
                m_carry.name = info.name;
                m_carry.until = time(nullptr) + SHOWPILOT_CARRY_SECONDS;
            }
            LogInfo(VB_PLUGIN, "ShowPilot: '%s' finished its item as the schedule changes over; '%s', queued after it, plays first in the next playlist\n",
                    name.c_str(), info.name.c_str());
            return false;
        }

        // Top-level playlist: at the end of its lead-in, play the request
        // remembered at the changeover.
        if (section != "LeadIn") return false;
        if (Player::INSTANCE.GetStatus() != FPP_STATUS_PLAYLIST_PLAYING) return false;
        Carry c;
        {
            std::lock_guard<std::mutex> lk(m_carryMutex);
            if (m_carry.name.empty()) return false;
            if (time(nullptr) > m_carry.until) {
                LogInfo(VB_PLUGIN, "ShowPilot: no playlist reached the end of its lead-in in time; '%s' is left to the listener\n",
                        m_carry.name.c_str());
                m_carry = Carry();
                return false;
            }
            c = m_carry;
        }
        Json::Value cfg = Player::INSTANCE.GetConfig();
        if (cfg.get("name", "").asString() != name) return false;
        int leadIn = cfg["leadIn"].isArray() ? (int)cfg["leadIn"].size() : 0;
        if (item + 1 < leadIn) return false;    // the rest of the lead-in runs first
        PendingInfo info;
        if (loadPending(info) && info.requestPlaylists.count(name)) return false;
        {
            std::lock_guard<std::mutex> lk(m_carryMutex);
            if (m_carry.name != c.name) return false;
            m_carry = Carry();
        }
        Player::INSTANCE.InsertPlaylistAsNext(c.playlist, c.position, c.position);
        writeChangeoverNote(name);
        LogInfo(VB_PLUGIN, "ShowPilot: playing '%s', waiting since the changeover, before '%s' starts its songs\n",
                c.name.c_str(), name.c_str());
        return true;
    }

    void handleQueryNext(const Json::Value &playlist, const std::string &section, int item)
    {
        std::string name = playlist.get("name", "").asString();
        if (name.empty()) return;

        // Only the top-level playlist. Inserted playlists (ShowPilot's own
        // request queue, anything else inserted) report their own name here.
        if (name != Player::INSTANCE.GetPlaylistName()) return;

        std::set<std::string> cooled;
        if (!loadCooldowns(name, cooled)) return;

        // We're on the playlist thread holding its (recursive) mutex, so this
        // reflects the live, in-memory order — including a shuffled order.
        Json::Value cfg = Player::INSTANCE.GetConfig();
        if (cfg.get("name", "").asString() != name) return;

        const Json::Value &main = cfg["mainPlaylist"];
        if (!main.isArray() || main.empty()) return;
        int leadIn = cfg["leadIn"].isArray() ? (int)cfg["leadIn"].size() : 0;
        int mainSize = (int)main.size();

        int nextIdx;
        if (section == "MainPlaylist") {
            nextIdx = item + 1;
        } else if (section == "LeadIn") {
            if (item + 1 < leadIn) return;   // next is still lead-in
            nextIdx = 0;
        } else {
            return;                          // lead-out: never touched
        }
        // End of main playlist: FPP handles loop/lead-out itself; jumping
        // across the loop boundary would bypass its loop accounting.
        if (nextIdx < 0 || nextIdx >= mainSize) return;

        std::string nextName = entryName(main[nextIdx]);
        if (nextName.empty() || !cooled.count(nextName)) return;

        int j = nextIdx;
        while (j < mainSize) {
            std::string n = entryName(main[j]);
            if (n.empty() || !cooled.count(n)) break;
            j++;
        }
        if (j >= mainSize) {
            LogInfo(VB_PLUGIN, "ShowPilot: '%s' is in cooldown but every remaining item is too; letting it play\n",
                    nextName.c_str());
            return;
        }

        JumpJob job;
        job.playlist = name;
        job.repeat = playlist.get("repeat", 0).asInt();
        job.expectedPos = leadIn + nextIdx + 1;
        job.targetPos = leadIn + j;
        job.cooledName = nextName;
        job.targetName = entryName(main[j]);
        {
            std::lock_guard<std::mutex> lk(m_jobMutex);
            m_job = job;
            m_hasJob = true;
        }
        m_jobCv.notify_one();
        LogInfo(VB_PLUGIN, "ShowPilot: next item '%s' is in cooldown; will continue at '%s'\n",
                job.cooledName.c_str(), job.targetName.c_str());
    }

    void cooldownWorker()
    {
        while (true) {
            JumpJob job;
            {
                std::unique_lock<std::mutex> lk(m_jobMutex);
                m_jobCv.wait(lk, [this] { return m_stopWorker || m_hasJob; });
                if (m_stopWorker) return;
                job = m_job;
                m_hasJob = false;
            }
            try {
                runJump(job);
            } catch (...) {
                LogWarn(VB_PLUGIN, "ShowPilot: cooldown jump error (ignored)\n");
            }
        }
    }

    void runJump(const JumpJob &job)
    {
        // Player::GetInfo() takes the playlist mutex, so this blocks until the
        // transition that fired query_next has fully completed. Then confirm
        // FPP really is on the cooled item before touching anything — an
        // inserted request, a manual command, or a schedule change in between
        // means the situation changed and we leave it alone.
        for (int attempt = 0; attempt < 20; attempt++) {
            if (m_stopWorker) return;
            Json::Value info = Player::INSTANCE.GetInfo();
            if (info.get("name", "").asString() != job.playlist) return;
            if (Player::INSTANCE.GetPlaylistName() != job.playlist) return;
            int pos = Player::INSTANCE.GetPosition();
            if (pos == job.expectedPos) {
                Player::INSTANCE.StartPlaylist(job.playlist, job.repeat, job.targetPos);
                LogInfo(VB_PLUGIN, "ShowPilot: skipped cooled '%s', continuing at '%s'\n",
                        job.cooledName.c_str(), job.targetName.c_str());
                return;
            }
            if (pos > job.expectedPos) return;   // already moved past it
            std::this_thread::sleep_for(std::chrono::milliseconds(5));
        }
    }

    // fppd runs as root and /tmp is world-writable, so never follow a
    // symlink or reuse a non-FIFO someone else planted at this path.
    // Caller holds m_mutex.
    void openFifoLocked()
    {
        struct stat st;
        if (lstat(SHOWPILOT_FIFO_PATH, &st) != 0) {
            if (mkfifo(SHOWPILOT_FIFO_PATH, 0660) != 0 && errno != EEXIST) {
                LogWarn(VB_PLUGIN, "ShowPilot: mkfifo failed: %s\n", strerror(errno));
                return;
            }
            // The audio daemon runs as fpp, not root.
            if (struct passwd *pw = getpwnam("fpp")) {
                if (lchown(SHOWPILOT_FIFO_PATH, pw->pw_uid, pw->pw_gid) != 0) {
                    LogWarn(VB_PLUGIN, "ShowPilot: chown of FIFO failed: %s\n", strerror(errno));
                }
            }
        } else if (!S_ISFIFO(st.st_mode)) {
            if (!m_warnedNotFifo) {
                LogWarn(VB_PLUGIN, "ShowPilot: %s exists and is not a FIFO; ignoring it\n", SHOWPILOT_FIFO_PATH);
                m_warnedNotFifo = true;
            }
            return;
        }

        // Non-blocking: fails with ENXIO until the daemon has its end open,
        // and never blocks fppd if the daemon stops reading.
        m_fd = open(SHOWPILOT_FIFO_PATH, O_WRONLY | O_NONBLOCK | O_NOFOLLOW | O_CLOEXEC);
        if (m_fd < 0) {
            LogDebug(VB_PLUGIN, "ShowPilot: FIFO not ready (daemon not running): %s\n", strerror(errno));
            return;
        }
        if (fstat(m_fd, &st) != 0 || !S_ISFIFO(st.st_mode)) {
            close(m_fd);
            m_fd = -1;
            return;
        }
        fchmod(m_fd, 0660);
        LogInfo(VB_PLUGIN, "ShowPilot: FIFO opened: %s\n", SHOWPILOT_FIFO_PATH);
    }

    // Called from fppd's media threads; m_fd is shared, so serialize.
    void write(const std::string &message)
    {
        std::lock_guard<std::mutex> lock(m_mutex);
        if (m_fd < 0) {
            // The daemon may have started since the last attempt.
            openFifoLocked();
            if (m_fd < 0) return;
        }

        ssize_t ret = ::write(m_fd, message.c_str(), message.size());
        if (ret < 0 && (errno == EPIPE || errno == ENXIO)) {
            // Daemon closed its end — reopen on the next message.
            close(m_fd);
            m_fd = -1;
        }
        // EAGAIN means the pipe is full: drop the message rather than block.
    }
};

extern "C" {
    FPPPlugin *createPlugin() {
        return new ShowPilotPlugin();
    }
}
