using System;
using System.Collections.Generic;
using System.Security.AccessControl;

namespace Sokna.Windows.Qa
{
    // Candidate transformation: never accesses or changes a filesystem path.
    // Unknown ACE types and explicit writers fail closed.
    public static class MaintenanceStateAclFilter
    {
        public static byte[] RemoveInheritedWriters(byte[] input, string[] trusted, int writeRights, int expectedRemoved)
        {
            var allowed = new HashSet<string>(trusted, StringComparer.Ordinal);
            var known = new HashSet<string>(new[] { "S-1-5-32-545", "S-1-5-11", "S-1-3-0" }, StringComparer.Ordinal);
            var raw = new RawSecurityDescriptor(input, 0);
            var original = raw.DiscretionaryAcl;
            if (original == null) throw new InvalidOperationException("STATE_ACL_NULL_DACL_REFUSED");
            var filtered = new RawAcl(original.Revision, original.Count);
            uint mask = unchecked((uint)writeRights) | 0x50000000u;
            int removed = 0;
            for (int i = 0; i < original.Count; i++)
            {
                var ace = original[i] as CommonAce;
                if (ace == null || ace.IsCallback ||
                    (ace.AceQualifier != AceQualifier.AccessAllowed && ace.AceQualifier != AceQualifier.AccessDenied))
                    throw new InvalidOperationException("STATE_ACL_UNSUPPORTED_ACE");
                if (ace.AceQualifier == AceQualifier.AccessAllowed &&
                    !allowed.Contains(ace.SecurityIdentifier.Value) && (unchecked((uint)ace.AccessMask) & mask) != 0)
                {
                    if ((ace.AceFlags & AceFlags.Inherited) == 0 || !known.Contains(ace.SecurityIdentifier.Value))
                        throw new InvalidOperationException("STATE_ACL_RAW_WRITER_UNQUALIFIED");
                    removed++;
                    continue;
                }
                var bytes = new byte[ace.BinaryLength];
                ace.GetBinaryForm(bytes, 0);
                var copy = GenericAce.CreateFromBinaryForm(bytes, 0);
                copy.AceFlags &= ~AceFlags.Inherited;
                filtered.InsertAce(filtered.Count, copy);
            }
            if (removed != expectedRemoved || removed <= 0)
                throw new InvalidOperationException("STATE_ACL_RAW_WRITER_COUNT_MISMATCH");
            raw.DiscretionaryAcl = filtered;
            raw.SetFlags(raw.ControlFlags | ControlFlags.DiscretionaryAclProtected);
            var output = new byte[raw.BinaryLength];
            raw.GetBinaryForm(output, 0);
            return output;
        }
    }
}
