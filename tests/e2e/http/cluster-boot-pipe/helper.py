"""Line echo helper for http/cluster-boot-pipe, started by the application at
boot over proc_open pipes: answers each line after a short random delay."""
import random
import sys
import time

for line in sys.stdin:
    time.sleep(random.random() * 0.01)
    sys.stdout.write(line)
    sys.stdout.flush()
