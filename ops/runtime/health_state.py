"""Transient probe failures close admissions while the supervisor keeps retrying.

No READY is inferred from a timeout, an old success or malformed inventory.
Explicit stop, failed child and protected source gates remain independent.
"""
class HealthState:
    def __init__(self):
        self.ok = False
        self.failures = 0
        self.last = {}

    def verify(self, probe):
        try:
            value = probe()
            if value.get('pass') is not True:
                raise RuntimeError('Health probe did not pass')
            self.last = value
            self.ok = True
        except Exception as error:
            self.ok = False
            self.failures += 1
            self.last = {'pass':False, 'reason':'health_verification_failed',
                         'error_type':type(error).__name__, 'failures':self.failures}
        return self.last
