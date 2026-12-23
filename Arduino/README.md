# RFID attendance device

## Snake exhibition game

The device portal includes a Snake game controlled from its phone page. The
ESP8266 displays the board and score on its OLED; the phone sends direction
commands over a WebSocket on port 81. Attendance scanning and queued uploads
pause while the game is active and resume when the game is exited or the phone
disconnects.

Before compiling, install **WebSockets** by Markus Sattler from the Arduino IDE
Library Manager. The firmware uses `WebSocketsServer.h` from that library.

After uploading the firmware, connect the phone to the same Wi-Fi network as
the device, open its settings page, and use **Start / restart** and the arrow
buttons. When the device is in setup-hotspot mode, connect to that hotspot and
open `http://192.168.4.1`. The admin login is printed to the serial monitor.
