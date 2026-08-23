#include <ESP8266WiFi.h>
#include <ESP8266HTTPClient.h>
#include <ArduinoOTA.h>

#include <AudioFileSourceHTTPStream.h>
#include <AudioFileSourceID3.h>
#include <AudioGeneratorMP3.h>
#include <AudioOutputI2S.h>

// ================== KONFIGURACJA ==================
const char* ssid = "TWOJE_WIFI_SSID";
const char* password = "TWOJE_WIFI_HASLO";

const char* otaHostname = "wc-music-d1-mini";
const char* otaPassword = "TWOJE_HASLO_OTA";

const char* playlistUrl = "http://192.168.1.100/wc-music/config/wc-playlist.txt";
const char* configUrl = "http://192.168.1.100/wc-music/config/wc-config.txt";

const int MAX_TRACKS = 120;
const unsigned long NEXT_TRACK_DELAY_MS = 800;
// ===================================================

float gainValue = 0.9;

AudioGeneratorMP3* mp3 = nullptr;
AudioFileSourceHTTPStream* file = nullptr;
AudioFileSourceID3* id3 = nullptr;
AudioOutputI2S* out = nullptr;

String tracks[MAX_TRACKS];
int trackCount = 0;
int lastTrackIndex = -1;
unsigned long nextTrackAt = 0;

void setupOta() {
  ArduinoOTA.setHostname(otaHostname);
  ArduinoOTA.setPassword(otaPassword);

  ArduinoOTA.onStart([]() {
    Serial.println("OTA start");
    if (mp3 && mp3->isRunning()) {
      mp3->stop();
    }
  });

  ArduinoOTA.onEnd([]() {
    Serial.println("OTA end");
  });

  ArduinoOTA.onError([](ota_error_t error) {
    Serial.printf("OTA error: %u\n", error);
  });

  ArduinoOTA.begin();
  Serial.print("OTA gotowe. Host: ");
  Serial.println(otaHostname);
}

bool loadConfig() {
  WiFiClient client;
  HTTPClient http;

  Serial.println("Pobieram config...");

  if (!http.begin(client, configUrl)) {
    Serial.println("config: http.begin FAIL");
    return false;
  }

  int code = http.GET();
  if (code != HTTP_CODE_OK) {
    Serial.printf("config: HTTP code %d\n", code);
    http.end();
    return false;
  }

  String body = http.getString();
  http.end();

  body.toLowerCase();
  body.replace("\r", "");

  int pos = body.indexOf("gain=");
  if (pos < 0) {
    Serial.println("config: brak gain=");
    return false;
  }

  String val = body.substring(pos + 5);
  val.trim();
  float g = val.toFloat();

  if (g >= 0.0 && g <= 1.0) {
    gainValue = g;
    Serial.print("config: gain = ");
    Serial.println(gainValue);
    return true;
  }

  Serial.println("config: gain poza zakresem");
  return false;
}

bool loadPlaylist() {
  trackCount = 0;

  WiFiClient client;
  HTTPClient http;

  Serial.println("Pobieram playliste...");

  if (!http.begin(client, playlistUrl)) {
    Serial.println("playlist: http.begin FAIL");
    return false;
  }

  int code = http.GET();
  if (code != HTTP_CODE_OK) {
    Serial.printf("playlist: HTTP code %d\n", code);
    http.end();
    return false;
  }

  String body = http.getString();
  http.end();
  body.replace("\r", "");

  int start = 0;
  while (start < (int)body.length() && trackCount < MAX_TRACKS) {
    int end = body.indexOf('\n', start);
    if (end < 0) {
      end = body.length();
    }

    String line = body.substring(start, end);
    line.trim();

    if (line.length() > 0) {
      tracks[trackCount++] = line;
      Serial.print("Dodany utwor: ");
      Serial.println(line);
    }

    start = end + 1;
  }

  Serial.print("Liczba utworow: ");
  Serial.println(trackCount);

  if (trackCount >= MAX_TRACKS) {
    Serial.println("Uwaga: osiagnieto MAX_TRACKS, reszta playlisty pominieta");
  }

  return trackCount > 0;
}

void cleanupPlayer() {
  if (mp3) {
    if (mp3->isRunning()) {
      mp3->stop();
    }
    delete mp3;
    mp3 = nullptr;
  }

  if (id3) {
    delete id3;
    id3 = nullptr;
  }

  if (file) {
    delete file;
    file = nullptr;
  }
}

int chooseRandomTrack() {
  if (trackCount <= 1) {
    return 0;
  }

  int idx = random(trackCount);
  if (idx == lastTrackIndex) {
    idx = (idx + 1) % trackCount;
  }

  return idx;
}

bool playRandomTrack() {
  if (trackCount == 0) {
    Serial.println("Brak utworow do odtworzenia");
    return false;
  }

  cleanupPlayer();

  int idx = chooseRandomTrack();
  lastTrackIndex = idx;

  String url = tracks[idx];
  Serial.print("Odtwarzam: ");
  Serial.println(url);

  file = new AudioFileSourceHTTPStream(url.c_str());
  id3 = new AudioFileSourceID3(file);
  mp3 = new AudioGeneratorMP3();

  if (!mp3->begin(id3, out)) {
    Serial.println("MP3 begin FAIL");
    cleanupPlayer();
    nextTrackAt = millis() + NEXT_TRACK_DELAY_MS;
    return false;
  }

  return true;
}

void connectWifi() {
  WiFi.mode(WIFI_STA);
  WiFi.hostname(otaHostname);
  WiFi.setSleep(false);
  WiFi.begin(ssid, password);

  Serial.print("Lacze z WiFi");
  while (WiFi.status() != WL_CONNECTED) {
    delay(200);
    Serial.print(".");
  }

  Serial.println();
  Serial.print("Polaczono, IP: ");
  Serial.println(WiFi.localIP());
}

void setup() {
  Serial.begin(115200);
  delay(200);

  Serial.println();
  Serial.println("Start WC music");

  randomSeed(ESP.getCycleCount());

  connectWifi();
  setupOta();

  if (!loadConfig()) {
    Serial.print("Config FAIL, uzywam gain: ");
    Serial.println(gainValue);
  }

  out = new AudioOutputI2S();
  out->SetPinout(15, 2, 3); // BCLK=D8 GPIO15, LRC=D4 GPIO2, DIN=RX GPIO3
  out->SetGain(gainValue);

  Serial.print("Gain ustawiony na: ");
  Serial.println(gainValue);

  if (!loadPlaylist()) {
    Serial.println("Blad playlisty, nie gram nic");
    return;
  }

  playRandomTrack();
}

void loop() {
  ArduinoOTA.handle();

  if (WiFi.status() != WL_CONNECTED) {
    cleanupPlayer();
    connectWifi();
    loadConfig();
    loadPlaylist();
    nextTrackAt = millis() + NEXT_TRACK_DELAY_MS;
    return;
  }

  if (mp3 && mp3->isRunning()) {
    if (!mp3->loop()) {
      Serial.println("Koniec utworu albo blad dekodera");
      cleanupPlayer();
      nextTrackAt = millis() + NEXT_TRACK_DELAY_MS;
    }
    return;
  }

  if (trackCount > 0 && millis() >= nextTrackAt) {
    playRandomTrack();
  }
}
