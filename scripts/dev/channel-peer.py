# @author Florent HAZARD <f.hazard@sowapps.com>
"""Read the Linux peer PID of an already connected channel on inherited descriptor 3."""
import os
import socket
import struct
import sys

try:
    with socket.socket(fileno=3) as peer:
        pid, uid, _ = struct.unpack('3i', peer.getsockopt(socket.SOL_SOCKET, socket.SO_PEERCRED, 12))
    if uid != os.getuid() or pid <= 0:
        sys.exit(1)
    print(pid, int(os.path.samefile(f'/proc/{pid}/exe', '/proc/self/exe')))
except (ValueError, OSError):
    sys.exit(1)
